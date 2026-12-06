<?php
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeToolInterface.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/recipe_tools/JoinerySiteTool.php'));

/**
 * search_joinery_docs — find the sections of the Joinery documentation this
 * site runs that answer a question (JoineryDocs). Read-only and local: the
 * documents are on this server, and nothing is sent anywhere.
 *
 * @version 1.2 - the first Joinery read of a turn carries JoinerySiteTool::RULES; read another with joinery_site read_doc
 * @version 1.1 - an address only as the documentation writes it
 * @version 1.0
 */
class SearchJoineryDocsTool implements RecipeToolInterface {

	public static function name(): string {
		return 'search_joinery_docs';
	}

	public static function description(): string {
		return 'Search the Joinery documentation for the release this site runs. Use it before answering anything '
			. 'about how Joinery works: its settings, admin pages, plugins, AI models, mail, backups, setup. '
			. 'Never answer such a question from general knowledge or a web search: Joinery decides things '
			. '(which AI models are offered, where a setting lives) that another product\'s documentation does not '
			. 'describe. Returns the best matching section in full and a short excerpt of the others, each with '
			. 'its path and heading; read another with joinery_site read_doc. Cite what you used as path > heading. '
			. 'Give a page\'s address only exactly as the documentation writes it, starting with /; never build one. '
			. 'A bare name such as admin_x is a file, not an address: name the menu and tab instead.';
	}

	public static function inputSchema(): array {
		return array(
			'type' => 'object',
			'properties' => array(
				'query' => array('type' => 'string', 'description' => 'Words the documentation would use, e.g. "Venice models trust" or "mailbox hostname".'),
				'count' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 10, 'description' => 'How many sections (default 5).'),
			),
			'required' => array('query'),
		);
	}

	public function execute(array $input, ToolContext $ctx) {
		$query = trim((string)($input['query'] ?? ''));
		if ($query === '') {
			return array('content' => 'search_joinery_docs error: empty query.', 'is_error' => true);
		}
		$hits = JoineryDocs::search($query, (int)($input['count'] ?? 5));
		if (!$hits) {
			return 'No section of the Joinery documentation matches "' . $query . '". Try other words the documentation '
				. 'would use. If nothing answers it, say the documentation does not cover it and suggest the Help button '
				. '(the support desk) rather than guessing.';
		}
		$out = array();
		foreach ($hits as $i => $h) {
			$where = $h['path'] . ' > ' . $h['heading'];
			if ($h['plugin'] !== '' && !$h['active']) {
				$where .= ' (plugin ' . $h['plugin'] . ', not active on this site)';
			}
			$body = $i === 0 ? JoineryDocs::cap($h['body'], JoineryDocs::SECTION_CAP) : JoineryDocs::cap($h['body'], JoineryDocs::EXCERPT);
			$out[] = '## ' . $where . "\n" . $body;
		}
		return JoinerySiteTool::withRules($ctx, implode("\n\n", $out));
	}
}
