<?php
/** @joinery-test
 * name: stored_text_not_escaped
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * Text is stored and handed back as text, and escaped once, where it is shown.
 * Two places escaped it on the way in or out and had their callers decode it
 * again (found 2026-12-11 building admin table escaping):
 *  - GeneralError stored err_context as <pre> around escaped text; it is text
 *    now, and context_text() still reads a row stored the old way.
 *  - OrderItem::get_data() escaped every string it returned.
 *
 * Run: php tests/unit/stored_text_not_escaped_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('An error\'s context is text, whichever way the row was stored');

$text = "#0 /x/a.php(3): f('<b>&amp;')\n#1 {main}";
check(GeneralError::context_text($text) === $text, 'a context stored as text reads back unchanged, entities and tags included');
check(GeneralError::context_text('<pre>' . htmlentities($text) . '</pre>') === $text, 'a row stored escaped inside <pre> reads back as the same text');
$frames = ProblemReportBundle::traceFrames($text);
check(($frames[0] ?? '') === "#0 /x/a.php(3): f()", 'the problem report reads its trace from the text', json_encode($frames));
$src = (string)file_get_contents(PathHelper::getIncludePath('data/general_errors_class.php'));
check(strpos($src, "'<pre>'.htmlentities(") === false, 'logError() no longer wraps the context in escaped <pre>');

section('An order line\'s recorded data comes back as recorded');

$item = new OrderItem(NULL);
$item->set('odi_product_info', base64_encode(serialize(array('comment' => 'Tom & Jerry <3', 'q' => array('question' => 'Site', 'answer' => 'a&b.example')))));
$data = $item->get_data();
check(($data['comment'] ?? null) === 'Tom & Jerry <3', 'a string comes back unescaped', (string)($data['comment'] ?? ''));
check(($data['q']['answer'] ?? null) === 'a&b.example', 'an array comes back as it was');
$empty = new OrderItem(NULL);
check($empty->get_data() === array(), 'a line with no recorded data has none');
foreach (array('plugins/store/admin/admin_orders.php', 'plugins/store/admin/admin_stripe_orders.php') as $page) {
	check(strpos((string)file_get_contents(PathHelper::getIncludePath($page)), 'html_entity_decode') === false, basename($page) . ' does not decode the note again');
}

harness_finish();
