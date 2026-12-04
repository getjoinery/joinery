<?php
/**
 * The words a plugin's areas answer at, and the owner's three actions on
 * them (specs/plugin_page_addresses.md §2.5): rename an area's word, take a
 * word another area holds, free a retired word. Each is a POST.
 *
 * @version 1.1 - redirect after each change
 * @version 1.0
 */

function admin_plugin_addresses_logic(array $input): LogicResult {
	$plugin = (string)($input['plugin'] ?? '');
	if (!PluginHelper::isPluginName($plugin) || !is_dir(PathHelper::getAbsolutePath('plugins/' . $plugin))) {
		return LogicResult::error('There is no plugin named ' . $plugin . '.');
	}
	$row = Plugin::get_by_plugin_name($plugin);
	if (!$row || $row->is_uninstalled()) {
		return LogicResult::error('The plugin ' . $plugin . ' is not installed.');
	}

	$message = '';
	$message_type = 'success';
	$self = '/admin/admin_plugin_addresses?plugin=' . rawurlencode($plugin);
	if (LibraryFunctions::isFormSubmission()) {
		$action = (string)($input['action'] ?? '');
		$area = (string)($input['area'] ?? '');
		try {
			if ($action === 'rename') {
				$word = strtolower(trim((string)($input['word'] ?? '')));
				PluginAreas::rename($plugin, $area, $word);
				return LogicResult::redirect($self . '&done=moved&area=' . rawurlencode($area));
			} elseif ($action === 'take') {
				list($scope, $word) = array_pad(explode(':', (string)($input['held_word'] ?? ''), 2), 2, '');
				PluginAreas::give($scope, $word, $plugin, $area);
				return LogicResult::redirect($self . '&done=moved&area=' . rawurlencode($area));
			} elseif ($action === 'free') {
				$scope = (string)($input['scope'] ?? '');
				$word = (string)($input['word'] ?? '');
				PluginAreas::free($scope, $word);
				return LogicResult::redirect($self . '&done=freed&word=' . rawurlencode($word));
			}
		} catch (InvalidArgumentException $e) {
			$message = $e->getMessage();
			$message_type = 'danger';
		}
	} else {
		// After a change: what it did. An area is named from the declared state; a
		// freed word comes from the URL, held to the word rule and escaped at output.
		$done = (string)($input['done'] ?? '');
		$declared = PluginAreas::declared($plugin);
		if ($done === 'moved' && isset($declared[(string)($input['area'] ?? '')])) {
			$area = (string)$input['area'];
			$message = "The $area area answers at " . PluginAreas::basePath($plugin, $area) . '.';
		} elseif ($done === 'freed' && preg_match(PluginAreas::LABEL_PATTERN, (string)($input['word'] ?? ''))) {
			$message = "'" . $input['word'] . "' is free, and no longer forwards.";
		}
	}

	$areas = PluginAreas::status($plugin);

	// Words other areas hold, by scope, that an area here could take: 'scope:word' => label.
	$held = array('public' => array(), 'profile' => array());
	foreach (PluginAreas::rows() as $r) {
		if ($r['plugin'] === $plugin) {
			continue;
		}
		$where = ($r['scope'] === 'profile' ? '/profile/' : '/') . $r['word'];
		$held[$r['scope']][$r['scope'] . ':' . $r['word']] = $where . ' (' . $r['plugin'] . ' area ' . $r['area']
			. ($r['status'] === 'retired' ? ', retired' : '') . ')';
	}

	try {
		$display_name = (string)PluginHelper::getInstance($plugin)->getDisplayName();
	} catch (Throwable $e) {
		$display_name = $plugin;
	}

	return LogicResult::render(array(
		'plugin'       => $plugin,
		'display_name' => $display_name !== '' ? $display_name : $plugin,
		'active'       => PluginHelper::isPluginActive($plugin),
		'areas'        => $areas,
		'held'         => $held,
		'message'      => $message,
		'message_type' => $message_type,
	));
}
