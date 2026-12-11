<?php
/** @joinery-admin class=config */
/**
 * Admin: a sandboxed plugin's page, drawn from its manifest.
 * See adm/logic/admin_sandbox_page_logic.php.
 *
 * @version 1.4 - a table's cells are text, or Markup where they are HTML
 * @version 1.3 - a table's cells by its model's own columns and their types (spec sandboxed_plugin_model_files)
 * @version 1.2 - a framed page: its frame and core's bridge, frame-src naming the framed route alone
 * @version 1.1 - a page drawn by the plugin's view: its cleaned body under the provenance line
 * @version 1.0
 */
require_once(PathHelper::getIncludePath('adm/logic/admin_sandbox_page_logic.php'));

$page_vars = process_logic(admin_sandbox_page_logic(array_merge($_GET, $_POST)));
$session = $page_vars['session'];
$tz = $session->get_timezone();
$plugin = $page_vars['plugin'];
$manifest = $page_vars['manifest'];
$sbx_page = $page_vars['page'];
$here = $page_vars['here'];

$page = new AdminPage();
if (!empty($page_vars['framed'])) {
	// The frame may be navigated nowhere but the framed route.
	$page->restrict_frames_to(SandboxPages::frameSource());
}
$page->admin_header(array(
	'menu-id'        => 'sbx-' . $plugin . '-' . $sbx_page['slug'],
	'page_title'     => $manifest->title() . ': ' . $sbx_page['title'],
	'readable_title' => $sbx_page['title'],
	// One crumb when the page is titled like its plugin (the keys would meet).
	'breadcrumbs'    => $manifest->title() === $sbx_page['title']
		? array($sbx_page['title'] => '')
		: array(
			$manifest->title() => SandboxPluginManager::adminPageUrl($plugin, $manifest->adminPages()[0]['slug']),
			$sbx_page['title'] => '',
		),
	'session'        => $session,
));

/** One stored value for a table cell: text, or Markup where it is HTML. */
$cell = function ($value, ?array $field) use ($tz) {
	$type = strtolower((string)($field['type'] ?? ''));
	if ($value === null || $value === '') {
		return '';
	}
	if ($type === 'bool' || $type === 'boolean') {
		return $value && $value !== 'f' ? 'Yes' : 'No';
	}
	if ($type === 'json' || $type === 'jsonb') {
		$decoded = is_string($value) ? json_decode($value, true) : $value;
		return Markup::format('<code>%s</code>', mb_substr(json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 300));
	}
	if (strpos($type, 'timestamp') === 0) {
		if (is_string($value) && preg_match('~^\d{4}-\d\d-\d\d \d\d:\d\d~', $value)) {
			return LibraryFunctions::convert_time($value, 'UTC', $tz, 'M j, Y g:i A');
		}
	}
	return Markup::join(preg_split('/\r\n|\n|\r/', mb_substr((string)$value, 0, 500)), Markup::of("<br />\n"));
};

// A framed page: the plugin's own document, in a sealed frame.
if (!empty($page_vars['framed'])) {
	$page->begin_box(array('title' => $sbx_page['title']));
	echo SandboxPages::frameMarkup($manifest, 'admin', $sbx_page);
	$page->end_box();
}

// A page the plugin's own view drew: its cleaned body under a line naming it.
if (isset($page_vars['drawn'])) {
	$drawn = $page_vars['drawn'];
	$page->begin_box(array('title' => $drawn['title'] ?? $sbx_page['title']));
	echo SandboxPages::provenance($manifest);
	if ($drawn['ok']) {
		echo SandboxPages::bodyOpen() . $drawn['html'] . '</div>';
	} else {
		echo '<p>' . htmlspecialchars((string)$drawn['message']) . '</p>';
	}
	$page->end_box();
}

foreach ($page_vars['sections'] as $data) {
	$section = $data['section'];
	$i = $data['index'];
	$title = $section['title'] ?? '';
	switch ($section['type']) {
		case 'text':
			$page->begin_box(array('title' => $title !== '' ? $title : $sbx_page['title']));
			echo '<p>' . nl2br(htmlspecialchars($section['text'])) . '</p>';
			$page->end_box();
			break;

		case 'table':
			// tableheader() prints its headers as HTML; these are the
			// plugin author's words.
			$page->tableheader(array_map('htmlspecialchars', array_values($data['columns'])), array('title' => $title));
			foreach ($data['rows'] as $row) {
				$values = array();
				foreach (array_keys($data['columns']) as $column) {
					$values[] = $cell($row->get($column), $data['fields'][$column] ?? null);
				}
				$page->disprow($values);
			}
			$page->endtable();
			break;

		case 'form':
			$page->begin_box(array('title' => $title !== '' ? $title : 'Run'));
			$formwriter = $page->getFormWriter('sbxform' . $i, array('action' => $here));
			$formwriter->begin_form();
			$formwriter->hiddeninput('action', array('value' => 'form'));
			$formwriter->hiddeninput('section', array('value' => (string)$i));
			SandboxPages::renderFormFields($formwriter, $section);
			$formwriter->submitbutton('btn_sbx_' . $i, $section['submit_label'] ?? 'Submit');
			$formwriter->end_form();
			$page->end_box();
			break;

		case 'settings':
			$page->begin_box(array('title' => $title !== '' ? $title : 'Settings'));
			$formwriter = $page->getFormWriter('sbxsettings', array('action' => $here));
			$formwriter->begin_form();
			$formwriter->hiddeninput('action', array('value' => 'settings'));
			SettingsFieldRenderer::renderSource($formwriter, $plugin);
			$formwriter->submitbutton('btn_sbx_settings', 'Save settings');
			$formwriter->end_form();
			$page->end_box();
			break;
	}
}

$page->admin_footer();
?>
