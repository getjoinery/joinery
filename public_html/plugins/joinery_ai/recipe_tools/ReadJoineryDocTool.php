<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeToolInterface.php'));

/**
 * read_joinery_doc — read one section of the Joinery documentation this site
 * runs, or list a document's headings (JoineryDocs). Read-only and local; a
 * path is looked up among the documents found, never opened as given.
 *
 * @version 1.0
 */
class ReadJoineryDocTool implements RecipeToolInterface {

	public static function name(): string {
		return 'read_joinery_doc';
	}

	public static function description(): string {
		return 'Read a section of the Joinery documentation in full, by the path and heading search_joinery_docs '
			. 'gave. Without a heading it lists the document\'s headings.';
	}

	public static function inputSchema(): array {
		return array(
			'type' => 'object',
			'properties' => array(
				'path' => array('type' => 'string', 'description' => 'The document path, e.g. plugins/joinery_ai/docs/faq/ai.md.'),
				'heading' => array('type' => 'string', 'description' => 'The section heading, or its last part. Leave out to list the headings.'),
			),
			'required' => array('path'),
		);
	}

	public function execute(array $input, ToolContext $ctx) {
		$path = (string)($input['path'] ?? '');
		$r = JoineryDocs::read($path, (string)($input['heading'] ?? ''));
		if ($r === null) {
			return array('content' => 'read_joinery_doc: no document "' . $path . '" here. Use a path search_joinery_docs returned.',
				'is_error' => true);
		}
		$note = ($r['plugin'] !== '' && !$r['active']) ? ' (plugin ' . $r['plugin'] . ', not active on this site)' : '';
		if ($r['text'] === null) {
			return ($r['found'] ? 'Headings in ' : 'No such heading. Headings in ') . $path . $note . ":\n- "
				. implode("\n- ", $r['headings']);
		}
		return '## ' . $path . ' > ' . $r['heading'] . $note . "\n" . $r['text'];
	}
}
