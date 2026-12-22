<?php
/** @joinery-test
 * name: component_display_name
 * tier: db
 * env: any
 * needs: []
 * covers: [public_html/includes/ThemeManager.php, public_html/data/themes_class.php, public_html/includes/CoreSettingOptions.php, public_html/theme/**theme.json]
 */
/**
 * A theme's readable name, wherever one is shown: display_name in its
 * theme.json, else displayName, else name, else its folder
 * (ComponentBase::display_name_of()).
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('Which word of the manifest is the name');
foreach (array(
	'display_name' => array(array('display_name' => 'Readable', 'displayName' => 'Camel', 'name' => 'folder-name'), 'Readable'),
	'displayName where there is no display_name' => array(array('displayName' => 'Camel', 'name' => 'folder-name'), 'Camel'),
	'name where there is neither' => array(array('name' => 'folder-name'), 'folder-name'),
	'the folder where there is none' => array(array('version' => '1.0.0'), 'the-folder'),
	'an empty display_name is none' => array(array('display_name' => '  ', 'name' => 'folder-name'), 'folder-name'),
	'a display_name that is not text is none' => array(array('display_name' => array('x'), 'name' => 'folder-name'), 'folder-name'),
	'spaces around it are dropped' => array(array('display_name' => ' Readable '), 'Readable'),
) as $label => $case) {
	$got = ComponentBase::display_name_of($case[0], 'the-folder');
	check($got === $case[1], $label, $got);
}

section('Every theme here is called the same everywhere');
$options = CoreSettingOptions::themes();
$sync = new ReflectionMethod('ThemeManager', 'storedDisplayName');
$listed = array();
foreach (Theme::get_all_themes_with_status() as $row) {
	$listed[$row['name']] = $row;
}
foreach (ThemeHelper::getAvailableThemes() as $folder => $theme) {
	$manifest = json_decode((string)file_get_contents(PathHelper::getAbsolutePath('theme/' . $folder . '/theme.json')), true);
	$want = $manifest['display_name'] ?? null;
	if (!is_string($want) || harness_is_fixture_manifest($manifest)) {
		continue;
	}
	check($theme->getDisplayName() === $want && ($options[$folder] ?? $want) === $want && $sync->invoke(null, $manifest, $folder) === $want
		&& (!isset($listed[$folder]) || !empty($listed[$folder]['theme']) || $listed[$folder]['display_name'] === $want),
		"$folder is '$want' to the page, the settings list, the sync and the Themes page");
}
check(mb_strlen($sync->invoke(null, array('display_name' => str_repeat('é', 150)), 'x')) === 100, 'a long name is cut to what the column holds');
check(count($listed) > 0, 'the Themes page has themes to list');

harness_finish();
