<?php
/** @joinery-test
 * name: markdown_renderer_safety
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * MarkdownRenderer link and image targets.
 *
 * The renderer escapes HTML first, but its link and image rules once put any
 * target straight into an href/src — so `[x](javascript:alert(1))` rendered a
 * live script link, and an image could point anywhere. Text other people write
 * (card comments, anything that arrives by email) goes through it, so the target
 * is now checked: http, https, mailto and relative targets become links; an image
 * is http, https or relative; everything else is shown as plain text.
 *
 * Run: php tests/run.php --filter=markdown_renderer_safety
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/MarkdownRenderer.php'));

section('Links to a script scheme are not links');

$bad = array(
	'javascript:alert(1)',
	'JaVaScRiPt:alert(1)',
	'  javascript:alert(1)',
	"java\tscript:alert(1)",
	"java\nscript:alert(1)",
	'data:text/html;base64,PHNjcmlwdD4=',
	'vbscript:msgbox(1)',
	'file:///etc/passwd',
);
foreach ($bad as $target) {
	foreach (array(false, true) as $restricted) {
		$html = MarkdownRenderer::render('[go](' . $target . ')', false, $restricted);
		check(strpos($html, '<a ') === false && strpos($html, 'href') === false,
			'no link for ' . json_encode($target) . ($restricted ? ' (restricted)' : ''),
			$html);
		check(strpos($html, 'go') !== false, 'the link text survives as text for ' . json_encode($target));
	}
}

section('Ordinary targets still link');

$good = array(
	'https://example.test/a?b=1&c=2',
	'http://example.test/',
	'mailto:person@example.test',
	'/profile/boards',
	'#section',
	'relative/page',
);
foreach ($good as $target) {
	$html = MarkdownRenderer::render('[go](' . $target . ')');
	check(strpos($html, '<a href="') !== false, 'link kept for ' . $target, $html);
}

section('Images: only http, https and relative, and none in the restricted profile');

check(strpos(MarkdownRenderer::render('![a](https://example.test/p.png)'), '<img src="https://example.test/p.png"') !== false,
	'an https image renders in the default profile');
check(strpos(MarkdownRenderer::render('![a](/assets/p.png)'), '<img ') !== false,
	'a relative image renders in the default profile');
check(strpos(MarkdownRenderer::render('![a](data:image/png;base64,AAAA)'), '<img') === false,
	'a data: image does not');
check(strpos(MarkdownRenderer::render('![a](javascript:alert(1))'), '<img') === false,
	'a javascript: image does not');
check(strpos(MarkdownRenderer::render('![a](mailto:x@y.test)'), '<img') === false,
	'a mailto: image does not');

$restricted_image = MarkdownRenderer::render('![tracker](https://example.test/p.png)', false, true);
check(strpos($restricted_image, '<img') === false, 'the restricted profile renders no image', $restricted_image);
check(strpos($restricted_image, 'tracker') !== false, 'but keeps the alt text');

section('Restricted profile: links leave the opener behind, headings carry no id');

$link = MarkdownRenderer::render('[go](https://example.test)', false, true);
check(strpos($link, 'rel="noopener noreferrer nofollow ugc"') !== false, 'external links drop the opener', $link);
check(strpos($link, 'target="_blank"') !== false, 'and open in a new tab');

$heading = MarkdownRenderer::render('# boards-app', false, true);
check(strpos($heading, ' id=') === false, 'a heading has no id of its own', $heading);
check(strpos($heading, '<h1') === false, 'and is not larger than the page\'s own headings', $heading);

$authored = MarkdownRenderer::render('# Title');
check(strpos($authored, '<h1 id="title">') !== false, 'the default profile still anchors headings');

section('Raw HTML stays escaped');

$html = MarkdownRenderer::render('<script>alert(1)</script> <img src=x onerror=alert(1)>', false, true);
check(strpos($html, '<script') === false && strpos($html, '<img') === false,
	'tags in the text are escaped', $html);

section('One construct written inside another ends no attribute');

// Every construct inside every other, three deep, read as a browser reads it:
// an element holds only the attributes the renderer writes.
$writes = array('A' => array('href', 'target', 'rel'), 'IMG' => array('src', 'alt'), 'CODE' => array('class'),
	'SPAN' => array('class', 'data-user-id'), 'TABLE' => array('class'),
	'H1' => array('id'), 'H2' => array('id'));
$inside = array('`" onclick=x`', '``a ` onclick=x``', "```\n\" onclick=x\n```", '@[n" onclick=x](user:7)', '[b](onclick=x)', '[b](http://q.test/on_click_x)',
	'![b](http://q.test/x.png)', '**" onclick=x **', '_onclick=x _', '__on click=x__', '*" onclick=x*', '# " onclick=x', '- " onclick=x', '> " onclick=x', '---', "\n\nonclick=x\n\n", '" onclick="x', '<b onclick=x>');
$around = array('![%s](http://h.test/p.png)', '![a](http://h.test/%s)', '![a](%s)', '[%s](http://h.test/p)', '[a](http://h.test/%s)', '[a](%s)', '@[%s](user:42)',
	'# %s', '- %s', '1. %s', "| %s | b |\n|---|---|\n| %s | c |", '> %s', '**%s**', '__%s__', '*%s*', '_%s_', '`%s`', "```\n%s\n```", 'x %s y');
foreach (array('default' => false, 'restricted' => true) as $profile => $restricted) {
	$drawn = 0;
	$wrong = array();
	$look = function (string $markdown) use (&$drawn, &$wrong, $writes, $restricted): void {
		$html = MarkdownRenderer::render($markdown, (bool)($drawn % 2), $restricted);
		$drawn++;
		$page = Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body>' . $html . '</body></html>', LIBXML_NOERROR);
		foreach ($page->body->querySelectorAll('*') as $element) {
			foreach ($element->attributes as $attribute) {
				if (!in_array($attribute->name, $writes[$element->tagName] ?? array(), true)) {
					$wrong[] = json_encode($markdown) . ' => ' . $element->tagName . ' ' . $attribute->name;
					return;
				}
			}
		}
		if (strpos($html, MarkdownRenderer::SENTINEL) !== false) { $wrong[] = json_encode($markdown) . ' => a placeholder is left'; }
	};
	foreach ($around as $outer) {
		foreach ($inside as $x) {
			$one = str_replace('%s', $x, $outer);
			$look($one);
			foreach ($around as $outermost) { $look(str_replace('%s', $one, $outermost)); }
		}
	}
	check(!$wrong, "$drawn texts, $profile profile: no attribute but the renderer's own", count($wrong) . ': ' . implode(' | ', array_slice($wrong, 0, 4)));
}

section('What is written in an address or a description stays there');

$html = MarkdownRenderer::render('[the report](https://example.test/report_2024_12_24.pdf) and ![a_b_c](https://example.test/a_b_c.png)');
check(strpos($html, 'href="https://example.test/report_2024_12_24.pdf"') !== false, 'an address with underscores is whole', $html);
check(strpos($html, 'src="https://example.test/a_b_c.png" alt="a_b_c"') !== false, 'an image\'s too, and its description', $html);
$html = MarkdownRenderer::render('![press `Save` now](/p.png)');
check(strpos($html, 'alt="press Save now"') !== false, 'code in a description is its words', $html);
$html = MarkdownRenderer::render('[**bold** and `code`](/x)');
check(strpos($html, '<a href="/x"><strong>bold</strong> and <code>code</code></a>') !== false, 'a link\'s text still takes emphasis and code', $html);
$html = MarkdownRenderer::render('[![logo](/logo.png)](https://example.test/)');
check(strpos($html, '<a href="https://example.test/">') !== false && strpos($html, '<img src="/logo.png" alt="logo">') !== false, 'an image in a link is still both', $html);
$html = MarkdownRenderer::render("## See [the plan](/plan_v2)");
check(strpos($html, '<h2 id="see-the-plan">See <a href="/plan_v2">the plan</a></h2>') !== false, 'a heading with a link is named by its words', $html);

harness_finish();
