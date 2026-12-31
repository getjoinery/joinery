<?php
/**
 * Public Documentation Page - Logic
 *
 * Mirrors adm/logic/admin_help_logic.php but with no permission check and a
 * /documentation base URL. Uses the shared DocsScanner.
 *
 * $vars['doc_path'] is what follows /documentation in the address asked. A
 * document has one address (DocsScanner::address()); asked for at another,
 * ?doc=KEY included, 'moved_to' names it and the view sends the visitor there.
 */

require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));
require_once(PathHelper::getIncludePath('includes/MarkdownRenderer.php'));
require_once(PathHelper::getIncludePath('includes/DocsScanner.php'));

function documentation_logic($vars) {

	$session = SessionControl::get_instance();
	$settings = Globalvars::get_instance();
	$docs_dir = PathHelper::getIncludePath('docs');
	$base_url = DocsScanner::PUBLIC_PATH;

	$doc_tree = DocsScanner::scan_all($docs_dir);

	$doc_path = trim((string)($vars['doc_path'] ?? ''), '/');
	$selected_doc = isset($vars['doc']) ? $vars['doc'] : '';
	if ($doc_path !== '') {
		// A path that names no document is not found under its own name.
		$selected_doc = DocsScanner::key_for_slug($doc_path, $doc_tree) ?? $doc_path;
	}
	$moved_to = '';
	$rendered_html = '';
	$page_title = 'Documentation';
	$error = '';
	$meta_description = '';

	if (!empty($selected_doc)) {
		$result = DocsScanner::load_doc($selected_doc, $docs_dir);
		if ($result['error']) {
			$error = $result['error'];
		} else {
			$address = DocsScanner::address($base_url, $selected_doc);
			if ($address !== $base_url . ($doc_path === '' ? '' : '/' . $doc_path)) {
				$moved_to = $address;
			}
			$current_doc_dir = DocsScanner::link_dir($selected_doc, $docs_dir);
			$rendered_html = MarkdownRenderer::render($result['content']);
			$rendered_html = MarkdownRenderer::rewrite_doc_links($rendered_html, $current_doc_dir, $base_url);
			$page_title = $result['title'];
			$meta_description = $result['description'];
		}
	} else {
		$index_path = $docs_dir . '/index.md';
		if (file_exists($index_path) && is_readable($index_path)) {
			$rendered_html = MarkdownRenderer::render(file_get_contents($index_path));
			$rendered_html = MarkdownRenderer::rewrite_doc_links($rendered_html, $docs_dir, $base_url);
		} else {
			$rendered_html = DocsScanner::render_landing($doc_tree, $base_url);
		}
	}

	$page_vars = array();
	$page_vars['settings'] = $settings;
	$page_vars['session'] = $session;
	$page_vars['doc_tree'] = $doc_tree;
	$page_vars['selected_doc'] = $selected_doc;
	$page_vars['rendered_html'] = $rendered_html;
	$page_vars['page_title'] = $page_title;
	$page_vars['error'] = $error;
	$page_vars['meta_description'] = $meta_description;
	$page_vars['base_url'] = $base_url;
	$page_vars['moved_to'] = $moved_to;

	return LogicResult::render($page_vars);
}
?>
