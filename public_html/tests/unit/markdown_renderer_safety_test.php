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
$profiles = array(
	'default' => fn($markdown, $soft) => MarkdownRenderer::render($markdown, $soft, false),
	'restricted' => fn($markdown, $soft) => MarkdownRenderer::render($markdown, $soft, true),
	'model text' => fn($markdown, $soft) => MarkdownRenderer::render_model_text($markdown, $soft),
	'model text by email' => fn($markdown, $soft) => MarkdownRenderer::render_model_text($markdown, $soft, true),
);
foreach ($profiles as $profile => $render) {
	$drawn = 0;
	$wrong = array();
	$look = function (string $markdown) use (&$drawn, &$wrong, $writes, $render): void {
		$html = $render($markdown, (bool)($drawn % 2));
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

section('Text a model wrote: an image only from this site\'s own files');

$site = rtrim(LibraryFunctions::get_absolute_url('/'), '/');
$host = substr($site, strpos($site, '://') + 3);
$scheme = substr($site, 0, strpos($site, '://'));
$bare = preg_replace('/:\d+$/', '', $host);
$fetched = function (string $html): array {
	$page = Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><head></head><body>' . $html . '</body></html>', LIBXML_NOERROR);
	$out = array();
	foreach ($page->body->querySelectorAll('img') as $image) { $out[] = $image->getAttribute('src'); }
	return $out;
};
foreach (array('/uploads/a_b_c.png', '/uploads/thumb/p.jpg', '/assets/images/logo.svg', '/static_files/p.png', '/plugins/joinery_ai/assets/p.png',
	'/theme/joinery-system/assets/img/p%20q.png', '/uploads/..a.png', $site . '/uploads/p.png', strtoupper($scheme) . '://' . strtoupper($host) . '/uploads/p.png') as $own) {
	$html = MarkdownRenderer::render_model_text('![a chart](' . $own . ')');
	check($fetched($html) === array($own), 'drawn: ' . str_replace($bare, 'SITE', $own), $html);
}
$elsewhere = array('https://elsewhere.test/?d=private+words', 'http://elsewhere.test/uploads/p.png', '//elsewhere.test/uploads/p.png', '/\\elsewhere.test/uploads/p.png',
	'\\\\elsewhere.test/uploads/p.png', $site . '.elsewhere.test/uploads/p.png', $scheme . '://x' . $host . '/uploads/p.png',
	$scheme . '://' . $host . '@elsewhere.test/uploads/p.png', $scheme . '://name:word@' . $host . '/uploads/p.png', $scheme . '://' . $bare . ':8/uploads/p.png',
	'ftp://' . $host . '/uploads/p.png', $site, $site . '/', $site . '/logout', '/logout', '/promo?d=private', '/uploads/p.png?d=private', '/uploads/p.png#x', '/uploads', '/uploads/', '/uploads//p.png',
	'/assets/../logout', '/assets/%2e%2e/logout', '/assets/.%2E/logout', '/assets/%2E./logout', '/assets/./../logout', '/assets/..', '/assets/%252e%252e/logout', '/assets/..%2flogout',
	'/assets/..%5clogout', '/assets\\..\\logout', "/assets/\x01../logout", '/assets/%0a', '/assetsx/p.png', '/plugins/a/b/assets/p.png', '/plugins/../assets/p.png', '/plugins/joinery_ai/views/p.png',
	'uploads/p.png', '?d=private', '/uploads/&#46;&#46;/logout', '/uploads/&period;&period;/logout');
$drawn = array();
$lost = array();
foreach ($elsewhere as $target) {
	foreach (array(false, true) as $soft) {
		$html = MarkdownRenderer::render_model_text('![a chart](' . $target . ')', $soft);
		if ($fetched($html)) { $drawn[] = json_encode($target) . ' ' . $html; }
		if (strpos($html, 'a chart') === false) { $lost[] = json_encode($target); }
	}
}
check(!$drawn, count($elsewhere) . ' other targets: none is fetched (other hosts, look-alikes, pages of this site, dot segments, queries)', implode(' | ', array_slice($drawn, 0, 4)));
check(!$lost, 'and each still shows its description', implode(' | ', $lost));
if (class_exists('Uri\\WhatWg\\Url')) {
	// What a browser would ask for, read by the rules a browser reads by.
	$off = array();
	foreach (array('/uploads/..a.png', '/uploads/a..', '/uploads/.../p.png', '/assets/a%20..%20/p.png', '/assets/;../p.png', '/assets/~/p.png') as $odd) {
		foreach ($fetched(MarkdownRenderer::render_model_text('![x](' . $odd . ')')) as $src) {
			$path = (new Uri\WhatWg\Url($src, new Uri\WhatWg\Url('https://site.test/chat')))->getPath();
			if (strpos($path, '/uploads/') !== 0 && strpos($path, '/assets/') !== 0) { $off[] = "$odd => $path"; }
		}
	}
	check(!$off, 'odd names that are drawn stay in their folder when a browser reads them', implode(' | ', $off));
}

$bad = '![x](https://elsewhere.test/p.png)';
$places = array('a quote' => "> $bad", 'a quote in a quote' => "> > $bad", 'the deepest quote' => str_repeat('> ', MarkdownRenderer::MAX_QUOTE_DEPTH + 1) . $bad, 'a list' => "- $bad\n1. $bad",
	'a table' => "| $bad | b |\n|---|---|\n| $bad | c |", 'a heading' => "# $bad", 'a link' => "[$bad](/a)", 'emphasis' => "**$bad** _{$bad}_", 'a quote in a list' => "- a\n\n> - $bad");
foreach ($places as $place => $markdown) {
	$html = MarkdownRenderer::render_model_text($markdown) . MarkdownRenderer::render_model_text($markdown, true);
	check($fetched($html) === array() && strpos($html, 'href="https://elsewhere.test/p.png"') !== false, "an image from elsewhere inside $place is a link", $html);
}
$html = MarkdownRenderer::render_model_text('> ![x](/uploads/p.png)');
check($fetched($html) === array('/uploads/p.png'), 'and this site\'s own is still drawn inside a quote', $html);

$html = MarkdownRenderer::render_model_text('![](https://elsewhere.test/a_b_c.png)');
check(strpos($html, '>https://elsewhere.test/a_b_c.png</a>') !== false, 'with no description the link shows its address, whole', $html);
check(strpos($html, 'target="_blank" rel="noopener noreferrer nofollow ugc"') !== false, 'the link leaves the opener and the referrer behind', $html);
$html = MarkdownRenderer::render_model_text('![x](javascript:alert(1)) ![y](data:image/png;base64,AAAA)');
check(strpos($html, 'href') === false && !$fetched($html), 'a script or data target is neither an image nor a link', $html);
$html = MarkdownRenderer::render_model_text('![x](/uploads/p.png) ![y](' . $site . '/uploads/p.png)', true, true);
check($fetched($html) === array() && substr_count($html, '<a href=') === 2, 'in an email every image is a link, this site\'s too', $html);
$same = "# T\n\n**b** [l](/x) `c`\n\n- a\n- b\n\n> q";
check(MarkdownRenderer::render_model_text($same, true) === MarkdownRenderer::render($same, true), 'all else reads as before');

// A new place that shows a model's text must come through the same door. The
// files that call render() itself, and whose text each one shows.
$known = array(
	'adm/logic/admin_help_logic.php' => 'our docs',
	'logic/documentation_logic.php' => 'our docs',
	'logic/markdown_preview_logic.php' => 'the writer\'s own text, back to the writer',
	'views/license.php' => 'our licence',
	'plugins/boards/includes/BoardsPayload.php' => 'members\' text, restricted',
	'plugins/forum/includes/Forum.php' => 'members\' text, restricted',
);
$callers = array();
$root = rtrim(PathHelper::getBasePath(), '/');
foreach (array('adm', 'ajax', 'api', 'data', 'includes', 'logic', 'plugins', 'tasks', 'theme', 'utils', 'views') as $folder) {
	if (!is_dir("$root/$folder")) { continue; }
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$folder", FilesystemIterator::SKIP_DOTS)) as $file) {
		if ($file->getExtension() !== 'php' || strpos($file->getPathname(), '/tests/') !== false) { continue; }
		if (strpos((string)file_get_contents($file->getPathname()), 'MarkdownRenderer::render(') !== false) {
			$callers[] = substr($file->getPathname(), strlen($root) + 1);
		}
	}
}
$new = array_diff($callers, array_keys($known));
check(!$new, 'no new caller of render(): text a model wrote goes through render_model_text()', implode(', ', $new));
check(in_array('views/license.php', $callers, true), 'and the search does find the callers there are');
check(strpos((string)file_get_contents("$root/plugins/joinery_ai/includes/RecipeRunner.php"), 'MarkdownRenderer::render_model_text($text, false, true)') !== false,
	'a recipe\'s result sent by email is drawn for an email');

harness_finish();
