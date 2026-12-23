<?php
/** @joinery-test
 * name: joinery_ai_joinery_site_tool
 * tier: db
 * env: dev-only
 * needs: [dev-web, installed-site]
 * timeout: 300
 */
/**
 * joinery_site (recipe_tools/JoinerySiteTool.php), specs/ai_chat_joinery_help.md:
 * Joinery help in the site's own chat at almost no cost to a chat that never
 * asks about Joinery.
 *
 *   - Budget: the two Joinery tools every chat carries stay within 2,100
 *     characters of description and schema; the rules are never in a chat's
 *     standing instructions.
 *   - The rules ride on the first Joinery read of a turn only, never on an
 *     error or a send.
 *   - The sends (ask_support, file_bug) and a missing or unknown action are
 *     queued for approval; the four reads run at once. The approval card says
 *     the site's details go with a send.
 *   - pages lists only what the asker's menu shows, and a word narrows it.
 *   - look is for administrators only, three a turn, pages on the site's own
 *     list only; a real look returns the page's outline.
 *   - health is for operators, and only with Data access on.
 *   - ask_support and file_bug refuse a member.
 *
 * @version 1.1 - the budget check counts real schemas: the registry finds a tool class loaded before it
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

if (!PluginHelper::isPluginActive('joinery_ai')) { harness_skip('joinery_ai plugin inactive'); harness_finish(); }

require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RecipeToolRegistry.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatRunner.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/ChatTurnContext.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/RiskHeuristic.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/recipe_tools/JoinerySiteTool.php'));
require_once(PathHelper::getIncludePath('plugins/joinery_ai/recipe_tools/SearchJoineryDocsTool.php'));

$conversation = function (int $owner, bool $data_access): AiConversation {
	$c = new AiConversation(NULL);
	$c->set('aic_owner_user_id', $owner);
	$c->set('aic_security_level', AiConversation::LEVEL_STANDARD);
	$c->set('aic_title', 'joinery_site test');
	$c->set('aic_model', 'qwen3:4b-instruct');
	$c->set('aic_data_access', $data_access);
	$c->save();
	$c->load();
	harness_register_row('aic_conversations', 'aic_conversation_id', (int)$c->key);
	return $c;
};
$text = function ($r): string { return is_array($r) ? (string)($r['content'] ?? '') : (string)$r; };
$is_error = function ($r): bool { return is_array($r) && !empty($r['is_error']); };

$admin  = make_user('JsAdmin', 10);
$staff  = make_user('JsStaff', 5);
$member = make_user('JsMember', 0);
$tool = new JoinerySiteTool();
$search = new SearchJoineryDocsTool();

section('Every chat pays a small, fixed amount');

$total = 0;
foreach (RecipeToolRegistry::schemasFor(ChatRunner::DOC_TOOLS) as $s) {
	$total += strlen($s['description']) + strlen(json_encode($s['input_schema']));
}
check(count(RecipeToolRegistry::schemasFor(ChatRunner::DOC_TOOLS)) === 2 && $total > 1000 && $total <= 2100,
	'the registry finds both Joinery tools, though this test loaded them first, and they stay within 2,100 characters (' . $total . ')');
check(strpos(ChatRunner::DEFAULT_SYSTEM_PROMPT, 'Joinery:') === false && strpos(ChatRunner::DEFAULT_SYSTEM_PROMPT, 'search_joinery_docs') === false,
	'the rules are not in a chat\'s standing instructions');
check(strpos(ChatRunner::DEFAULT_SYSTEM_PROMPT, 'any question') !== false,
	'the standing instructions say the chat answers any question, not only ones about the site');

section('The rules ride on the first Joinery read of a turn');

$ctx = new ChatTurnContext($conversation((int)$admin->key, false), (int)$admin->key);
$first = $search->execute(array('query' => 'backups restore'), $ctx);
check(strpos($text($first), JoinerySiteTool::RULES) === 0, 'the first read of a turn starts with the rules');
$second = $tool->execute(array('action' => 'pages'), $ctx);
check(strpos($text($second), JoinerySiteTool::RULES) === false, 'the second read of the turn does not');
$ctx2 = new ChatTurnContext($conversation((int)$admin->key, false), (int)$admin->key);
$err = $tool->execute(array('action' => 'read_doc', 'path' => 'nope.md'), $ctx2);
check($is_error($err) && strpos($text($err), JoinerySiteTool::RULES) === false, 'an error carries no rules');
$next = $tool->execute(array('action' => 'pages'), $ctx2);
check(strpos($text($next), JoinerySiteTool::RULES) === 0, 'and the turn\'s next read still gets them');

section('Sends wait for approval; reads run at once');

foreach (array('ask_support', 'file_bug') as $a) {
	check(RiskHeuristic::isMutating(array('name' => 'joinery_site', 'input' => array('action' => $a))), $a . ' is queued');
}
check(RiskHeuristic::isMutating(array('name' => 'joinery_site', 'input' => array())), 'a missing action is queued');
check(RiskHeuristic::isMutating(array('name' => 'joinery_site', 'input' => array('action' => 'look_at'))), 'an unknown action is queued');
foreach (JoinerySiteTool::READ_ACTIONS as $a) {
	check(!RiskHeuristic::isMutating(array('name' => 'joinery_site', 'input' => array('action' => $a))), $a . ' runs at once');
}
$card = $tool->renderProposedAction(array('action' => 'ask_support', 'question' => 'How do I restore?', 'summary' => 'Read docs/backups.md'));
check(strpos(implode("\n", $card), 'How do I restore?') !== false && strpos(implode("\n", $card), 'This site\'s details go with it') !== false,
	'the approval card shows the question verbatim and says the site\'s details go with it');
$card = $tool->renderProposedAction(array('action' => 'file_bug', 'summary' => 'The Activate button errors'));
check(strpos(implode("\n", $card), 'The Activate button errors') !== false && strpos(implode("\n", $card), 'This site\'s details go with it') !== false,
	'so does a bug report\'s');

section('pages: the asker\'s own menu');

$ctx = new ChatTurnContext($conversation((int)$admin->key, false), (int)$admin->key);
$all = $text($tool->execute(array('action' => 'pages'), $ctx));
check(strpos($all, '-> /admin/admin_themes') !== false && strpos($all, '-> /admin/admin_settings') !== false,
	'an administrator sees the Themes and Settings pages with their addresses');
$narrow = $text($tool->execute(array('action' => 'pages', 'word' => 'theme'), $ctx));
check(strpos($narrow, 'admin_themes') !== false && strpos($narrow, 'admin_settings') === false && strlen($narrow) < strlen($all) / 3,
	'a word narrows the list (' . strlen($narrow) . ' of ' . strlen($all) . ' characters)');
$ctx_m = new ChatTurnContext($conversation((int)$member->key, false), (int)$member->key);
$m_pages = $text($tool->execute(array('action' => 'pages'), $ctx_m));
check(strpos($m_pages, 'admin_settings') === false, 'a member sees no administrator pages');

section('look: administrators, three a turn, the site\'s own pages');

$ctx_s = new ChatTurnContext($conversation((int)$staff->key, false), (int)$staff->key);
$r = $text($tool->execute(array('action' => 'look', 'page' => '/admin/admin_themes'), $ctx_s));
check(strpos($r, 'administrators only') !== false, 'below 10 a look is refused in a plain sentence');
$ctx = new ChatTurnContext($conversation((int)$admin->key, false), (int)$admin->key);
$r = $tool->execute(array('action' => 'look', 'page' => '/admin/no_such_page_here'), $ctx);
check($is_error($r), 'a page off the site\'s own list is refused');
$r = $tool->execute(array('action' => 'look', 'page' => '/logout'), $ctx);
check($is_error($r), 'a page that acts on arrival is refused');
$r = $text($tool->execute(array('action' => 'look', 'page' => '/admin/admin_themes'), $ctx));
check(strpos($r, 'HTTP 200') !== false && strpos($r, 'button: Sync with Filesystem') !== false,
	'a real look returns the page\'s outline', substr($r, 0, 300));
$r = $tool->execute(array('action' => 'look', 'page' => '/admin/admin_themes'), $ctx);
check($is_error($r) && strpos($text($r), 'three looks') !== false, 'the fourth look of a turn is refused');

section('health: operators, with Data access on');

$r = $text($tool->execute(array('action' => 'health'), $ctx_s));
check(strpos($r, 'operators only') !== false, 'below operator level it is refused');
$ctx = new ChatTurnContext($conversation((int)$admin->key, false), (int)$admin->key);
$r = $text($tool->execute(array('action' => 'health'), $ctx));
check(strpos($r, 'needs Data access') !== false, 'with Data access off it says to turn it on');
$ctx = new ChatTurnContext($conversation((int)$admin->key, true), (int)$admin->key);
$r = $text($tool->execute(array('action' => 'health'), $ctx));
check(strpos($r, '"site"') !== false && strpos($r, UntrustedEnvelope::open($ctx->untrustedNonce())) !== false,
	'with Data access on it returns the facts, wrapped as untrusted');

section('Sends refuse a member');

$r = $tool->execute(array('action' => 'ask_support', 'question' => 'Help?'), $ctx_m);
check($is_error($r) && strpos($text($r), 'administrators') !== false, 'a member cannot ask Joinery support');
$r = $tool->execute(array('action' => 'ask_support'), $ctx_m);
check($is_error($r), 'ask_support with no question is refused');
$r = $tool->execute(array('action' => 'file_bug'), $ctx_m);
check($is_error($r), 'file_bug with no summary is refused');

harness_finish();
