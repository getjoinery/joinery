<?php
/** @joinery-admin class=config */
/**
 * Addresses: the word each of a plugin's areas answers at, with Rename, Take
 * a word another area holds, and Free a retired word
 * (specs/plugin_page_addresses.md §2.5).
 *
 * @version 1.1 - field ids per area
 * @version 1.0
 */

require_once(PathHelper::getIncludePath('adm/logic/admin_plugin_addresses_logic.php'));

$page_vars = process_logic(admin_plugin_addresses_logic(array_merge($_GET, $_POST)));
$session = SessionControl::get_instance();

$plugin = $page_vars['plugin'];
$areas = $page_vars['areas'];
$held = $page_vars['held'];
$self_url = '/admin/admin_plugin_addresses?plugin=' . rawurlencode($plugin);

$page = new AdminPage();
$page->admin_header(array(
	'menu-id' => 'system-plugins',
	'page_title' => 'Addresses: ' . $page_vars['display_name'],
	'readable_title' => 'Addresses: ' . $page_vars['display_name'],
	'breadcrumbs' => array(
		'Settings' => '/admin/admin_settings',
		'Plugins' => '/admin/admin_plugins',
		'Addresses' => '',
	),
	'session' => $session,
));

$page->begin_box(array('title' => 'Addresses: ' . $page_vars['display_name']));

if ($page_vars['message'] !== '') {
	echo '<div class="alert alert-' . htmlspecialchars($page_vars['message_type']) . '">' . htmlspecialchars($page_vars['message']) . '</div>';
}

echo '<p>Each part of this plugin answers at a word you choose: its pages are at <code>/word/...</code>, or <code>/profile/word/...</code> for member pages. '
	. 'Renaming a word keeps the old one, which sends visitors on to the new one until you free it. '
	. 'A part whose word is taken answers at its own address under the plugin\'s name until you give it one.</p>';
if (!$page_vars['active']) {
	echo '<p class="text-muted">The plugin is off: its pages do not answer, and it keeps its words for when it is turned on again.</p>';
}

if (empty($areas)) {
	echo '<p>This plugin has no parts with their own word.</p>';
}

$first_area = true;
foreach ($areas as $label => $area) {
	if (!$first_area) {
		echo '<hr>';
	}
	$first_area = false;
	echo '<h3>' . htmlspecialchars($label) . ($area['scope'] === 'profile' ? ' <small class="text-muted">(member pages)</small>' : '') . '</h3>';
	echo '<p>Answers at <code>' . htmlspecialchars($area['address']) . '</code>';
	if ($area['word'] === null) {
		echo ' &mdash; its own address under the plugin\'s name';
		if ($area['reason'] !== null) {
			echo ', because ' . htmlspecialchars($area['reason']);
		}
	}
	echo '. Suggested word: <code>' . htmlspecialchars($area['suggest']) . '</code>.</p>';

	// Rename
	$fw = $page->getFormWriter('rename_' . $label);
	$fw->begin_form();
	$fw->hiddeninput('action', '', array('value' => 'rename', 'id' => 'rename_action_' . $label));
	$fw->hiddeninput('area', '', array('value' => $label, 'id' => 'rename_area_' . $label));
	$fw->textinput('word', 'New word', array(
		'id' => 'word_' . $label,
		'value' => '',
		'placeholder' => $area['word'] ?? $area['suggest'],
		'required' => true,
		'helptext' => 'Lowercase letters, digits, _ and -.',
	));
	$fw->submitbutton('rename_submit', 'Rename', array('id' => 'rename_submit_' . $label));
	$fw->end_form();

	// Take a word another area holds
	if (!empty($held[$area['scope']])) {
		$fw = $page->getFormWriter('take_' . $label);
		$fw->begin_form();
		$fw->hiddeninput('action', '', array('value' => 'take', 'id' => 'take_action_' . $label));
		$fw->hiddeninput('area', '', array('value' => $label, 'id' => 'take_area_' . $label));
		$fw->dropinput('held_word', 'Take a word another plugin holds', array(
			'id' => 'held_word_' . $label,
			'options' => $held[$area['scope']],
			'empty_option' => '-- Choose a word --',
			'required' => true,
			'helptext' => 'The part that holds it now answers at its own address under its plugin\'s name.',
		));
		$fw->submitbutton('take_submit', 'Take this word', array('id' => 'take_submit_' . $label));
		$fw->end_form();
	}

	// Retired words
	if (!empty($area['retired'])) {
		echo '<p>Old words that still send visitors here:</p><ul>';
		foreach ($area['retired'] as $word) {
			$where = ($area['scope'] === 'profile' ? '/profile/' : '/') . $word;
			echo '<li><code>' . htmlspecialchars($where) . '</code> ';
			echo AdminPage::action_button('Free', $self_url, array(
				'hidden' => array('action' => 'free', 'scope' => $area['scope'], 'word' => $word),
				'confirm' => "Free $where? It stops sending visitors here, and any plugin may take it.",
				'class' => 'btn btn-sm btn-outline-secondary',
			));
			echo '</li>';
		}
		echo '</ul>';
	}
}

$page->end_box();
$page->admin_footer();
