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
 *  - the feed is well-formed XML whatever a title, a short description or the
 *    site's name holds, and a reader gets back what was typed.
 *
 * The pages are rendered in a child process, signed out
 * (tests/integration/fixtures/route_in_child.php).
 *
 * Run: php plugins/joinery_blog/tests/blog_text_test.php
 *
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
