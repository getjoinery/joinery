<?php
/** @joinery-test
 * name: fetch_url_reader
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * FetchUrlReader — the page the AI fetched is read in the parser jail, and
 * fetch_url itself never opens the bytes (specs/parser_jail.md).
 *
 * What a server says of its page is its own word: a charset nobody knows, or a byte
 * that is no text, neither ends the run nor loses the page.
 *
 * Run: php plugins/joinery_ai/tests/fetch_url_reader_test.php
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/joinery_ai/includes/FetchUrlReader.php'));

$read = function (string $html, string $mode = 'reader'): array {
	$r = DocumentText::parseWith('FetchUrlReader', $html, array('mode' => $mode));
	$a = json_decode((string)$r['text'], true);
	return array('status' => $r['status'], 'text' => (string)($a['text'] ?? ''), 'note' => (string)($a['note'] ?? ''), 'detail' => $r['detail']);
};

section('Reader mode: the article, as Markdown, through the subprocess');
$article = str_repeat('Engines of the analytical kind were described at length in the notes. ', 6);
$page = '<html><head><title>Notes on the Engine</title><style>.x{color:red}</style></head><body>'
	. '<nav><a href="/">Home</a> <a href="/about">About</a></nav>'
	. '<main><h1>The Engine</h1><p>' . $article . '</p><ul><li>one</li><li>two</li></ul>'
	. '<p>See <a href="https://example.com/more">more</a>.</p></main>'
	. '<footer>© nobody</footer><script>alert(1)</script></body></html>';
$r = $read($page);
check($r['status'] === DocumentText::OK, 'the page reads', $r['status'] . ' ' . (string)$r['detail']);
check(strpos($r['text'], "Notes on the Engine\n\n") === 0, 'the title leads', substr($r['text'], 0, 60));
check(strpos($r['text'], '# The Engine') !== false, 'headings become Markdown');
check(strpos($r['text'], '- one') !== false, 'lists become Markdown');
check(strpos($r['text'], '[more](https://example.com/more)') !== false, 'links survive as Markdown');
check(strpos($r['text'], 'Home') === false && strpos($r['text'], '©') === false, 'navigation and footer chrome are removed');
check(strpos($r['text'], 'alert(1)') === false && strpos($r['text'], 'color:red') === false, 'scripts and styles are removed');
check($r['note'] === '', 'no fallback note when the visible walk is enough');

section('Reader mode: escalation when the visible page is thin');
$body = str_repeat('Structured data carried the whole story where the markup had none. ', 5);
$jsonld = '<script type="application/ld+json">' . json_encode(array('@type' => 'Article', 'headline' => 'Hidden', 'articleBody' => $body)) . '</script>';
$r = $read('<html><head><title>T</title>' . $jsonld . '</head><body><div id="app"></div></body></html>');
check(strpos($r['text'], '# Hidden') !== false && strpos($r['text'], 'Structured data') !== false, 'JSON-LD is read when the DOM is empty');
check(strpos($r['note'], 'embedded data') !== false, 'and the note says so', $r['note']);

$r = $read('<html><body><p>short</p></body></html>');
check(strpos($r['note'], 'full-page text') !== false, 'a thin page with no embedded data falls to the full flatten', $r['note']);
check($r['text'] === 'short', 'and returns what there is', $r['text']);

section('Full mode');
$r = $read('<html><body><h1>A</h1><p>B</p><script>x()</script></body></html>', 'full');
check(strpos($r['text'], "A\n") === 0 && strpos($r['text'], 'B') !== false && strpos($r['text'], 'x()') === false,
	'full mode flattens blocks to lines and drops scripts', json_encode($r['text']));

section('Contract');
$r = $read('');
check($r['status'] === DocumentText::OK || $r['status'] === DocumentText::EMPTY, 'an empty page is not a failure', $r['status']);
$src = file_get_contents(PathHelper::getIncludePath('plugins/joinery_ai/recipe_tools/FetchUrlTool.php'));
foreach (array('DOMDocument', 'loadHTML', 'DOMXPath') as $token) {
	check(!preg_match('/^[^*\n]*\b' . $token . '\b/m', $src), 'fetch_url (pool side) never names ' . $token);
}
check(strpos($src, "DocumentText::parseWith('FetchUrlReader'") !== false, 'fetch_url hands the page to the jail');

section('What the server says of its page');
RecipeToolRegistry::all();   // loads the tools' files
$body_of = new ReflectionMethod('FetchUrlTool', 'extractReadableBody');
$fetched = function (string $type, string $body, bool $cut = false) use ($body_of): string {
	try { return (string)$body_of->invoke(null, new SafeHttpResponse(200, array('content-type' => $type), $body, 'https://example.com/a', $cut), 'https://example.com/a'); }
	catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); }
};
$said = $fetched('text/plain; charset=unknown-8bit', 'The harbour opens at nine.');
check(strpos($said, 'The harbour opens at nine.') !== false && strpos($said, 'Error') === false, 'a charset nobody knows: the text is read', $said);
$said = $fetched('text/plain', "The caf\xff opens at nine.");
check(strpos($said, 'opens at nine.') !== false && mb_check_encoding($said, 'UTF-8'), 'a byte that is no text: the rest of it is read', json_encode($said, JSON_INVALID_UTF8_SUBSTITUTE));
$said = $fetched('text/plain; charset=utf-8', substr('It costs nine €', 0, -1), true);
check(strpos($said, 'It costs nine') !== false && strpos($said, 'capped at') !== false && mb_check_encoding($said, 'UTF-8'), 'a download cut inside a character: what came is read', json_encode($said, JSON_INVALID_UTF8_SUBSTITUTE));
check(strpos($fetched('text/plain; charset=iso-8859-1', "caf\xe9"), 'café') !== false, 'one in a charset that is known is converted');
check(strpos($fetched('text/html; charset=unknown-8bit', $page), 'Notes on the Engine') !== false, 'and so with a page');

section('A tool that breaks ends its call, not the run');
/** A tool with a fault in its code. */
class FurBrokenTool implements RecipeToolInterface {
	public static function name(): string { return 'fur_broken'; }
	public static function description(): string { return 'Breaks.'; }
	public static function inputSchema(): array { return array('type' => 'object', 'properties' => array()); }
	public function execute(array $input, ToolContext $ctx) { return mb_convert_encoding('x', 'UTF-8', 'nobody-knows'); }
}
/** The run it is called in, keeping what is written about each call. */
class FurContext extends ChatTurnContext {
	use HoldsContent;
	public $written = array();
	public function __construct() {}
	public function beginToolCall(array $entry): void {}
	public function finishToolCall(array $entry): void { $this->written[] = $entry; }
}
$tools = new ReflectionProperty('RecipeToolRegistry', 'tools');
$tools->setValue(null, RecipeToolRegistry::all() + array('fur_broken' => 'FurBrokenTool'));
$ctx = new FurContext();
$log = tempnam(sys_get_temp_dir(), 'fur');
$was = ini_set('error_log', $log);
try { $answer = (new ReflectionMethod('AgentLoop', 'executeToolUse'))->invoke(null, array('name' => 'fur_broken', 'id' => 't1', 'input' => array()), $ctx); }
catch (Throwable $e) { $answer = array('content' => get_class($e) . ' left the loop'); }
ini_set('error_log', (string)$was);
$logged = (string)file_get_contents($log);
@unlink($log);
check(!empty($answer['is_error']) && ($answer['tool_use_id'] ?? '') === 't1' && strpos((string)$answer['content'], "'fur_broken' failed") !== false, 'the model is told that call failed', json_encode($answer));
check(count($ctx->written) === 1 && $ctx->written[0]['is_error'] && $ctx->written[0]['completed_time'], 'the call is recorded as ended', json_encode($ctx->written));
check(strpos($logged, 'ValueError') !== false && strpos((string)$answer['content'], 'mb_convert') === false, 'what broke is in the site\'s log, not in the answer', $logged);

harness_finish();
