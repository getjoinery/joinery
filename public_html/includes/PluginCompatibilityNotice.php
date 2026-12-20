<?php
/**
 * PluginCompatibilityNotice — the admin-header notice for a plugin the
 * compatibility check acted on (docs/plugin_developer_guide.md, "Reaching
 * core and other plugins").
 *
 * A plugin built on another names things in it directly. When that other
 * plugin no longer has one of them, the check switches the plugin off, and
 * an admin must hear of it wherever they are. Three things are said:
 *
 *   - a plugin was switched off, what it lost, and that it comes back on by
 *     itself once the two fit;
 *   - a plugin no longer fits and was left on, because the active theme needs
 *     it (or needs a plugin that requires it);
 *   - a plugin could not come back on, until an admin dismisses that line on
 *     the Plugins page.
 *
 * A plugin that is off with something missing for any other reason (it was
 * never switched on, or an admin keeps it off) raises nothing here: its row
 * on the Plugins page says it.
 *
 * Reads the stored column of the plugin rows only (PluginCompatibilityState);
 * it reads no plugin file.
 *
 * @version 1.0
 */
class PluginCompatibilityNotice {

	public static function render(): string {
		if (!Access::permits(10)) {
			return '';
		}
		$rows = array();
		foreach (new MultiPlugin() as $row) {
			if ($row->is_uninstalled()) {
				continue;
			}
			// Every row, for its name: a line names the plugin that changed.
			$state = PluginCompatibilityState::read($row);
			$rows[] = array(
				'name' => (string)$row->get('plg_name'),
				'display' => (string)$row->get_display_name(),
				'active' => $row->is_active(),
				'state' => $state,
			);
		}
		return self::forRows($rows);
	}

	/**
	 * The notice for a set of plugin rows, each array('name', 'display',
	 * 'active', 'state'). '' when none of them has anything to say.
	 */
	public static function forRows(array $rows): string {
		$display = array();
		foreach ($rows as $r) {
			$display[$r['name']] = $r['display'] !== '' ? $r['display'] : $r['name'];
		}
		$lines = array();
		foreach ($rows as $r) {
			$state = (array)$r['state'];
			$name = $display[$r['name']];
			$items = PluginCompatibilityState::openItems($state);
			$count = count($items);
			$things = $count === 1 ? '1 thing' : $count . ' things';
			$targets = array();
			foreach ($items as $item) {
				$t = (string)($item['target'] ?? '');
				$targets[$t] = $display[$t] ?? $t;
			}
			$of = implode(' and ', $targets);
			if (!empty($state['off_by_check']) && empty($r['active'])) {
				if (!empty($state['because_of'])) {
					$parent = $display[$state['because_of']] ?? (string)$state['because_of'];
					$lines[] = array($name . ' was switched off with ' . $parent . ', which it requires.', 'It comes back on by itself when ' . $parent . ' does.');
				} else {
					$lines[] = array($name . ' was switched off' . self::on($state) . ': ' . $of . ' no longer ' . ($count === 1 || count($targets) === 1 ? 'has ' : 'have ') . $things . ' it uses.',
						'It comes back on by itself when they fit.');
				}
			} elseif (!empty($state['left_on']) && !empty($r['active'])) {
				$lines[] = array($name . ' is running over ' . $of . ', which no longer ' . (count($targets) === 1 ? 'has ' : 'have ') . $things . ' it uses.',
					'It was left on because the active theme needs it. Change the theme or fix the plugin: an upgrade may fail while this stands.');
			} elseif (($state['note_kind'] ?? '') === 'failed' && !empty($state['note'])) {
				$lines[] = array($name . ': ' . (string)$state['note'], '');
			}
		}
		if (!$lines) {
			return '';
		}
		$esc = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
		$html = self::css() . '<div class="jy-compat-notice" role="status">';
		foreach ($lines as $line) {
			$html .= '<div class="jy-compat-notice__line"><strong>' . $esc($line[0]) . '</strong>'
				. ($line[1] !== '' ? ' ' . $esc($line[1]) : '') . '</div>';
		}
		return $html . '<div class="jy-compat-notice__line"><a href="/admin/admin_plugins">See what is missing on the Plugins page</a></div></div>';
	}

	/** " on 15 Dec" from the state's stored time, or ''. */
	private static function on(array $state): string {
		$t = strtotime((string)($state['time'] ?? '') . ' UTC');
		return $t ? ' on ' . gmdate('j M', $t) : '';
	}

	private static function css(): string {
		static $sent = false;
		if ($sent) {
			return '';
		}
		$sent = true;
		return '<style>'
			. '.jy-compat-notice{margin:0 0 1rem;padding:.75rem 1rem;border:1px solid #fcd34d;border-radius:6px;background:#fffbeb;color:#78350f;font-size:.95rem}'
			. '.jy-compat-notice__line+.jy-compat-notice__line{margin-top:.35rem}'
			. '</style>';
	}
}
