<?php
/** @joinery-test
 * name: blog_text
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/joinery_blog/data/comments_class.php, public_html/plugins/joinery_blog/admin/admin_comment_edit.php, public_html/plugins/joinery_blog/logic/post_logic.php, public_html/plugins/joinery_blog/views/rss20_feed.php, public_html/plugins/joinery_blog/views/post.php, public_html/theme/**joinery_blog/views/post.php]
 */
/**
 * Text on the blog is kept as typed and escaped where it is shown.
 *
 *  - a comment and its writer's name are stored as typed: "I <3 this" and
 *    "x < y" lose nothing, and a tag typed in one is text on every page that
 *    shows it, on the site's own post page and on each theme's;
 *  - a NUL in either is left out, and the text after it kept;
 *  - the comment.posted signal carries the start of the comment as typed;
 *  - a comment opened in its admin form shows whether it is approved, so
 *    correcting its text does not take it off the site;
 *  - a refused comment (a wrong anti-spam word) comes back in the form it was
 *    sent from, with the message and what was typed;
 *  - a member, and a visitor's network, may leave three comments a minute: the
 *    fourth comes back in its form;
 *  - an admin sees the account behind the name that was typed;
 *  - the feed is well-formed XML whatever a title, a short description or the
 *    site's name holds, and a reader gets back what was typed.
 *
 * The pages are rendered in a child process, signed out
 * (tests/integration/fixtures/route_in_child.php).
 *
 * Run: php plugins/joinery_blog/tests/blog_text_test.php
 *
 * @version 1.4 - three comments a minute
 * @version 1.3 - a refused comment keeps what was typed
 * @version 1.2 - a NUL in a comment
 * @version 1.1 - the comment's admin form
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/page.php');
harness_boot();
harness_set_setting_mem('email_dry_run', '1');

if (!PluginHelper::isPluginActive('joinery_blog')) {
	section('Text on the blog');
	harness_skip('joinery_blog active', 'the plugin is off on this deployment');
	harness_finish();
	return;
}

$run = bin2hex(random_bytes(3));
$child = PathHelper::getIncludePath('tests/integration/fixtures/route_in_child.php');
$render = function (string $path, array $settings = array()) use ($child): string {
	$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' route ' . escapeshellarg(ltrim($path, '/'));
	foreach (array_merge(array('blog_active=1', 'comments_active=1', 'show_comments=1', 'theme_template=default'), $settings) as $s) {
		$cmd .= ' ' . escapeshellarg($s);
	}
	return (string)shell_exec($cmd . ' 2>/dev/null');
};

$author = make_user('BtAuthor');
$post = function (string $title, string $summary) use ($author, $run): Post {
	static $n = 0;
	$post = new Post(NULL);
	$post->set('pst_title', $title);
	$post->set('pst_short_description', $summary);
	$post->set('pst_link', 'harnesstest-text-' . (++$n) . '-' . $run);
	$post->set('pst_body', '<p>Body</p>');
	$post->set('pst_usr_user_id', $author->key);
	$post->set('pst_is_published', true);
	$post->set('pst_is_on_homepage', true);
	$post->set('pst_published_time', gmdate('Y-m-d H:i:s'));
	$post->save();
	$post->load();
	harness_register_model('Post', $post->key);
	return $post;
};

section('A comment is kept as typed');
$on = $post(harness_fixture_name('text'), 'x');
$reader = make_user('BtReader');
$_SESSION['usr_user_id'] = (int)$reader->key;
$_SESSION['loggedin'] = true;
$_SESSION['permission'] = 0;
harness_set_setting_mem('comments_active', '1');
harness_set_setting_mem('default_comment_status', 'approved');
$typed = "I <3 this & if x < y then <b>bold</b> <script>alert('$run')</script> stays";
$name = "Ann <ann@x$run> & Co";
$comment = Comment::add_comment($on->key, SessionControl::get_instance(), array('cmt' => $typed, 'name' => $name));
harness_register_model('Comment', $comment->key);
$comment = new Comment($comment->key, TRUE);
check($comment->get('cmt_body') === $typed, 'the text', $comment->get('cmt_body'));
check($comment->get('cmt_author_name') === $name, 'and the name', (string)$comment->get('cmt_author_name'));
check($comment->display_title() === mb_substr($typed, 0, 100), 'its title is the start of it', $comment->display_title());

// A NUL is no character, and the database ends a text at one.
$cut = Comment::add_comment($on->key, SessionControl::get_instance(), array('cmt' => "Before\0 and after", 'name' => "Ann\0 Lee"));
harness_register_model('Comment', $cut->key);
$cut = new Comment($cut->key, TRUE);
check($cut->get('cmt_body') === 'Before and after' && $cut->get('cmt_author_name') === 'Ann Lee', 'a NUL is left out, and nothing after it is lost',
	$cut->get('cmt_body') . ' / ' . $cut->get('cmt_author_name'));
$cut->set('cmt_body', "Edited\0 text");
$cut->save();
$cut->load();
check($cut->get('cmt_body') === 'Edited text', 'the same when it is changed later', $cut->get('cmt_body'));
$refused = '';
try {
	$none = Comment::add_comment($on->key, SessionControl::get_instance(), array('cmt' => "\0\0", 'name' => 'Ann'));
	harness_register_model('Comment', $none->key);
} catch (SystemBaseException | DisplayableUserException $e) {
	$refused = get_class($e);
}
check($refused !== '', 'and one of nothing else is no comment', $refused);
$cut->soft_delete();

section('and escaped where it is shown');
foreach (array('default', 'phillyzouk-html5', 'galactictribune-html5', 'jeremytunnell-html5') as $theme) {
	if ($theme !== 'default' && !is_dir(PathHelper::getIncludePath('theme/' . $theme))) {
		harness_skip($theme, 'theme not on this deployment');
		continue;
	}
	$html = $render($on->get_url(), array('theme_template=' . $theme));
	check(strpos($html, 'I &lt;3 this &amp; if x &lt; y then &lt;b&gt;bold&lt;/b&gt;') !== false && strpos($html, 'Ann &lt;ann@x' . $run) !== false,
		"$theme: the reader sees what was typed");
	check(strpos($html, "<script>alert('$run')") === false && strpos($html, '<ann@x' . $run) === false, "$theme: a tag in it is text");
}
foreach (array(1 => 'approved', 0 => 'not approved') as $approved => $state) {
	$comment->set('cmt_is_approved', (bool)$approved);
	$comment->save();
	list($form) = harness_page_in_child('plugins/joinery_blog/admin/admin_comment_edit.php', array(
		'get' => array('cmt_comment_id' => (string)$comment->key), 'user' => (int)make_user('BtAdmin' . $approved, 10)->key, 'level' => 10));
	check(preg_match('~name="cmt_is_approved".*?<option value="(\d)" selected>(\w+)<~s', $form, $m) === 1 && $m[1] === (string)$approved && $m[2] === ($approved ? 'Yes' : 'No'),
		"its admin form opens as $state", json_encode(array_slice($m, 1)) . ' ' . strlen($form) . ' bytes');
}
$listed = file_get_contents(PathHelper::getIncludePath('plugins/joinery_blog/logic/post_logic.php'));
check(strpos($listed, "'comment_excerpt' => mb_substr((string)\$new_comment->get('cmt_body'), 0, 180)") !== false, 'the comment.posted signal carries its start as typed');
$_SESSION = array();

section('A comment that is refused is still in the form');
$comment->set('cmt_is_approved', true);
$comment->save();
$count = function () use ($on): int { return (new MultiComment(array('post_id' => $on->key)))->count_all(); };
$visitor = '2001:db8:' . dechex(random_int(1, 65535)) . ':' . dechex(random_int(1, 65535));
$from = $visitor . 'a::1';
$send = function (string $theme, array $form) use ($on, &$from): array {
	return harness_page_in_child(($theme === 'default' ? '' : "theme/$theme/") . 'plugins/joinery_blog/views/post.php', array(
		'uri' => $on->get_url(), 'get' => array('slug' => $on->get('pst_link')), 'post' => $form, 'server' => array('REMOTE_ADDR' => $from),
		'settings' => array('blog_active' => '1', 'comments_active' => '1', 'show_comments' => '1', 'comments_unregistered_users' => '1',
			'anti_spam_answer' => 'zen', 'use_captcha_comments' => '0', 'theme_template' => $theme)));
};
$long = "A long & careful reply $run <3";
$form = array('name' => "Vic & Co $run", 'cmt' => $long, 'antispam_question' => 'wrong');
foreach (array('default', 'phillyzouk-html5', 'galactictribune-html5', 'jeremytunnell-html5') as $theme) {
	if ($theme !== 'default' && !is_dir(PathHelper::getIncludePath('theme/' . $theme))) {
		harness_skip($theme, 'theme not on this deployment');
		continue;
	}
	$before = $count();
	// The form it was sent from, by the comment it replies to (0: the post itself).
	foreach ($theme === 'jeremytunnell-html5' ? array(0) : array(0, (int)$comment->key) as $parent) {
		list($html, $code, $err) = $send($theme, $form + ($parent ? array('cmt_comment_id_parent' => (string)$parent) : array()));
		$dom = new DOMDocument();
		$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
		$at = new DOMXPath($dom);
		$box = $parent ? "//*[@id='comment{$parent}container' or @id='reply-form-{$parent}']" : "//*[@id='add-comment']";
		$one = function (string $q) use ($at, $box): string { $n = $at->query($box . $q)->item(0); return $n ? trim($n->nodeName === 'input' ? $n->getAttribute('value') : $n->textContent) : '(none)'; };
		$what = $theme . ($parent ? ', a reply' : ', a comment');
		check($code === 200 && strpos($one("//*[@role='alert']"), 'correct value into the anti-spam field') !== false, "$what: the message is at its form", "$code " . $one("//*[@role='alert']") . substr($err, 0, 200));
		check($one("//textarea[@name='cmt']") === $long && $one("//input[@name='name']") === $form['name'], 'with what was typed still in it',
			$one("//textarea[@name='cmt']") . ' / ' . $one("//input[@name='name']"));
		check(substr_count($html, 'correct value into the anti-spam field') === 1 && $at->query("//textarea[@name='cmt'][normalize-space()]")->length === 1, 'and in no other form');
		if ($parent) {
			$node = $at->query($box)->item(0);
			check($node && !$node->hasAttribute('hidden') && strpos($node->getAttribute('style'), 'none') === false, 'which is open');
		}
	}
	check($count() === $before, "$theme: nothing is stored");
}
foreach (array('gone by now' => '999999999', 'sent as a list' => array('5')) as $what => $parent) {
	list($html, $code) = $send('default', $form + array('cmt_comment_id_parent' => $parent));
	$dom = new DOMDocument();
	$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
	$at = new DOMXPath($dom);
	$box = $at->query("//*[@id='add-comment']")->item(0);
	check($code === 200 && $box && strpos($box->textContent, 'correct value into the anti-spam field') !== false && strpos($box->textContent, $long) !== false,
		"a reply to a comment $what comes back in the form for the post", (string)$code);
}
list($html) = $send('default', array('name' => 'Vic', 'cmt' => "  \n", 'antispam_question' => 'zen'));
check(strpos($html, 'Please write a comment.') !== false, 'an empty one is told so');
list($html, $code) = $send('default', array('name' => array('Vic'), 'cmt' => array('x'), 'antispam_question' => 'zen'));
check($code === 200 && strpos($html, 'Please write a comment.') !== false, 'and so is one sent as a list', (string)$code);
$before = $count();
list(, $code) = $send('default', array('antispam_question' => 'Zen') + $form);
$new = (new MultiComment(array('post_id' => $on->key), array('comment_id' => 'DESC')))->first();
if ($new && $new->get('cmt_body') === $long) { harness_register_model('Comment', $new->key); }
check($count() === $before + 1 && $new->get('cmt_body') === $long && $code === 302, 'the right word stores it and goes back to the post', $code . ' ' . $count());
$from = '198.51.100.' . random_int(1, 250);
foreach (array('on this post' => array((string)$comment->key, (int)$comment->key), 'gone by now' => array('999999999', 0), 'sent as a list' => array(array('5'), 0)) as $what => list($parent, $under)) {
	list(, $code) = $send('default', array('antispam_question' => 'zen', 'cmt' => "$long $what", 'cmt_comment_id_parent' => $parent) + $form);
	$new = (new MultiComment(array('post_id' => $on->key), array('comment_id' => 'DESC')))->first();
	$mine = $new && $new->get('cmt_body') === "$long $what";
	if ($mine) { harness_register_model('Comment', $new->key); }
	check($mine && $code === 302 && (int)$new->get('cmt_comment_id_parent') === $under, "a reply to a comment $what is stored " . ($under ? 'under it' : 'as one on the post'), $code . ' ' . ($mine ? (int)$new->get('cmt_comment_id_parent') : 'not stored'));
}

section('Three comments a minute');
$left = function (string $text) use ($on): bool {
	$new = (new MultiComment(array('post_id' => $on->key), array('comment_id' => 'DESC')))->first();
	if (!$new || $new->get('cmt_body') !== $text) { return false; }
	harness_register_model('Comment', $new->key);
	return true;
};
$stored = array();
foreach (array('::1', '::2', ':9:9:9:9', '::4') as $n => $host) {
	$from = $visitor . $host;
	list($html, $code) = $send('default', array('name' => 'Vic', 'cmt' => "Visit $n $run", 'antispam_question' => 'zen'));
	$stored[] = $left("Visit $n $run");
}
check($stored === array(true, true, true, false), 'three from the addresses of one visitor\'s IPv6 network are stored, the fourth is not', json_encode($stored));
check($code === 200 && strpos($html, 'You are commenting quickly.') !== false && strpos($html, "Visit 3 $run") !== false, 'they are told so, with their text still in the form', (string)$code);
$from = '2001:db8:dddd:' . dechex(random_int(1, 65535)) . '::1';
$send('default', array('name' => 'Vic', 'cmt' => "Elsewhere $run", 'antispam_question' => 'zen'));
check($left("Elsewhere $run"), 'another network\'s is');
$fast = make_user('BtFast');
$_SESSION = array('usr_user_id' => (int)$fast->key, 'loggedin' => true, 'permission' => 0);
$stored = 0;
$told = '';
for ($n = 0; $n < 5; $n++) {
	try {
		$new = Comment::add_comment($on->key, SessionControl::get_instance(), array('cmt' => "Fast $n $run", 'name' => 'Somebody Else'));
		harness_register_model('Comment', $new->key);
		$stored++;
	} catch (CommentRefused $e) { $told = $e->getMessage(); }
}
$_SESSION = array();
check($stored === 3 && preg_match('/Try again in \d+ seconds/', $told) === 1, 'a member may leave three', $stored . ' ' . $told);

section('An admin sees who wrote it');
$admin = (int)make_user('BtLook', 10)->key;
foreach (array('admin_comment' => array('cmt_comment_id' => (string)$new->key), 'admin_comments' => array('offset' => '0')) as $page => $get) {
	list($html) = harness_page_in_child("plugins/joinery_blog/admin/$page.php", array('get' => $get, 'user' => $admin, 'level' => 10));
	check(preg_match('~Somebody Else \(<a href=.\?/admin/admin_user\?usr_user_id=' . $fast->key . '~', str_replace('"/admin', '"?/admin', str_replace("'/admin", "'?/admin", $html))) === 1,
		"$page: the account beside the name that was typed", strlen($html) . ' bytes');
}

section('The feed is well-formed whatever is typed');
$title = 'Café & "Bar" <i>x</i> ' . "\x0B" . $run . ' — 5 > 3';
$summary = 'Ends early ]]> & goes <b>on</b> ' . $run;
$post($title, $summary);
$raw = $render(PluginAreas::pagePath('joinery_blog', 'blog', 'rss20_feed'), array('site_name=Salt & Pepper <Club>'));
libxml_use_internal_errors(true);
$feed = simplexml_load_string($raw);
$errors = array_map(function ($e) { return trim($e->message); }, array_slice(libxml_get_errors(), 0, 3));
check($feed !== false, 'it parses as XML', implode('; ', $errors));
$item = null;
foreach ($feed ? $feed->channel->item : array() as $one) {
	if (strpos((string)$one->title, $run . ' —') !== false) { $item = $one; }
}
check($item !== null && (string)$item->title === str_replace("\x0B", '', $title), 'the title comes back as typed, less a character XML cannot carry', $item ? (string)$item->title : 'no item');
check($item !== null && (string)$item->description === $summary, 'the description too, "]]>" and all', $item ? (string)$item->description : 'no item');
check($feed !== false && (string)$feed->channel->title === 'Salt & Pepper <Club>', 'and the site\'s name');
check($item !== null && strpos((string)$item->link, 'http') === 0 && (string)$item->link === (string)$item->guid, 'each post has its address');

harness_finish();
