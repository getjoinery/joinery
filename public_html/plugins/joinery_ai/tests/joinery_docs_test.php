<?php
/** @joinery-test
 * name: joinery_ai_joinery_docs
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/docs/**, public_html/plugins/**.md, public_html/plugins/**plugin.json]
 */
/**
 * The assistant's search of the Joinery documentation (JoineryDocs,
 * search_joinery_docs, joinery_site read_doc): it finds the section that answers,
 * reads one by path and heading, says when a plugin is not active, and never
 * opens a path it did not find. Runs on a scratch tree, then once on this
 * install's own documents.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!class_exists('JoineryDocs')) {
	section('Joinery docs');
	check(true, 'skipped: the joinery_ai plugin is not active on this site');
	harness_finish();
	return;
}

section('A scratch tree');
$tree = harness_scratch_dir('joinery_docs');
@mkdir($tree . '/docs/faq', 0700, true);
@mkdir($tree . '/plugins/fixture/docs', 0700, true);
@mkdir($tree . '/plugins/kept/docs', 0700, true);
file_put_contents($tree . '/docs/backups.md', "# Backups\n\nIntro.\n\n## Restore\n\nHow to restore a backup onto a new server.\n\n```\n# not a heading\n```\n\n## Keys\n\nThe envelope key.\n");
file_put_contents($tree . '/docs/faq/ai.md', "# AI\n\n## Which models can I choose?\n\nJoinery decides which models a provider offers.\n");
file_put_contents($tree . '/plugins/fixture/plugin.json', '{"name": "Fixture"}');
file_put_contents($tree . '/plugins/fixture/docs/overview.md', "# Fixture\n\n## Zebra settings\n\nStripes live on the settings page.\n");
file_put_contents($tree . '/plugins/kept/plugin.json', '{"name": "Kept", "included_in_publish": false}');
file_put_contents($tree . '/plugins/kept/docs/overview.md', "# Kept\n\n## Okapi\n\nNever shipped.\n");
file_put_contents($tree . '/secret.md', "# Secret\n\n## Okapi\n\nOutside the docs.\n");

JoineryDocs::$root = $tree;
$docs = JoineryDocs::documents();
check(isset($docs['docs/backups.md'], $docs['docs/faq/ai.md'], $docs['plugins/fixture/docs/overview.md']),
	'core, FAQ and plugin documents are found', implode(', ', array_keys($docs)));
check(!isset($docs['plugins/kept/docs/overview.md']) && !isset($docs['secret.md']),
	'a plugin kept off releases and a file outside docs/ are not');

$hits = JoineryDocs::search('restore backup new server');
check($hits && $hits[0]['path'] === 'docs/backups.md' && $hits[0]['heading'] === 'Backups > Restore',
	'the section holding every word comes first', json_encode(array_slice(array_column($hits, 'heading'), 0, 3)));
check(!in_array('Backups > not a heading', array_column(JoineryDocs::sectionsOf('docs/backups.md', file_get_contents($tree . '/docs/backups.md')), 'heading'), true),
	'a # line inside fenced code is not a heading');
$hits = JoineryDocs::search('which models choose');
check($hits && $hits[0]['path'] === 'docs/faq/ai.md', 'a FAQ answer is found by its question');
check(JoineryDocs::search('okapi') === array(), 'nothing outside the shipped documents is searched');
check(JoineryDocs::search('the and for') === array(), 'a query of stopwords searches nothing');

$r = JoineryDocs::read('docs/backups.md', 'Restore');
check($r && $r['found'] && strpos($r['text'], 'new server') !== false, 'a section reads by the last part of its heading');
$r = JoineryDocs::read('docs/backups.md');
check($r && $r['text'] === null && in_array('Backups > Keys', $r['headings'], true), 'without a heading, the headings are listed');
$r = JoineryDocs::read('docs/backups.md', 'Nope');
check($r && !$r['found'], 'a wrong heading says so and lists the real ones');
foreach (array('../secret.md', 'secret.md', '/etc/passwd', 'docs/../secret.md', 'plugins/kept/docs/overview.md') as $bad) {
	check(JoineryDocs::read($bad) === null, 'a path it did not find is never opened: ' . $bad);
}

section('The tools');
require_once(PathHelper::getIncludePath('plugins/joinery_ai/recipe_tools/SearchJoineryDocsTool.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/recipe_tools/JoinerySiteTool.php'));
check(SearchJoineryDocsTool::name() === 'search_joinery_docs' && JoinerySiteTool::name() === 'joinery_site',
	'the tools carry the names chat offers');
check(ChatRunner::DOC_TOOLS === array('search_joinery_docs', 'joinery_site'), 'chat offers both, and only these two');
$site_tool = new JoinerySiteTool();
$ctx_docs = new class implements ToolContext {
	use HoldsContent;
	public function actingUserId(): int { return 0; }
	public function ownerTimezone(): string { return 'UTC'; }
	public function untrustedNonce(): string { return 'n'; }
	public function endpointTrust(): string { return 'local'; }
	public function setEndpointTrust(string $trust): void {}
	public function allowedModels(): array { return array(); }
	public function allowedActions(): array { return array(); }
	public function queuesWrites(): bool { return false; }
	public function enqueueProposedAction(array $tool_use): array { return array(); }
	public function executesInline(string $tool_name): bool { return true; }
	public function writeProvenance(): string { return 'test'; }
	public function ownerScopedReads(?string $model_class = null): bool { return true; }
	public function sealedReadsAllowed(): bool { return false; }
	public function shouldContinue(): ?array { return null; }
	public function shouldAbort(): bool { return false; }
	public function beginToolCall(array $entry): void {}
	public function finishToolCall(array $entry): void {}
	public function appendToolCall(array $entry): void {}
	public function emitText(string $delta): void {}
	public function noteActivity(string $label): void {}
};
$read = $site_tool->execute(array('action' => 'read_doc', 'path' => 'docs/backups.md', 'heading' => 'Keys'), $ctx_docs);
check(is_string($read) && strpos($read, '## docs/backups.md > ') === 0, 'joinery_site read_doc reads a section', is_string($read) ? substr($read, 0, 80) : json_encode($read));
$read = $site_tool->execute(array('action' => 'read_doc', 'path' => '../secret.md'), $ctx_docs);
check(is_array($read) && !empty($read['is_error']), 'and refuses a path it did not find');
JoineryDocs::$root = null;

section('This install\'s own documents');
$hits = JoineryDocs::search('Venice models who decides');
check($hits && in_array('plugins/joinery_ai/docs/faq/ai.md', array_column(array_slice($hits, 0, 3), 'path'), true),
	'a question about Venice models finds the AI FAQ', json_encode(array_column(array_slice($hits, 0, 3), 'heading')));

harness_finish();
