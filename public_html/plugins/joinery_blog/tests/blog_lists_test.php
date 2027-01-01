<?php
/** @joinery-test
 * name: blog_lists
 * tier: db
 * env: dev-only
 * needs: []
 * covers: plugins/joinery_blog/data/posts_class.php, plugins/joinery_blog/logic/blog_logic.php, plugins/joinery_blog/logic/post_logic.php, plugins/joinery_blog/views/blog.php, plugins/joinery_blog/views/post.php, theme/**joinery_blog/views/blog.php, theme/**joinery_blog/views/post.php, views/site-directory.php, views/sitemap.php
 */
/**
 * What a visitor is shown of the blog follows one rule, Post::public_list_options().
 *
 * No list of posts holds one that is unpublished, unlisted ('Is listed and
 * searchable?' set to No) or deleted: not the blog, its Pinned and Recent, a
 * theme's own lists, the site directory or the sitemap. An unlisted post's page
 * opens for whoever has the link and asks search engines to leave it out.
 *
 * A tag's page lists the posts the blog itself would list under it, and a tag
 * with none has no page and no link.
 *
 *  - a post that is unpublished, unlisted or deleted is on no tag's page, even
 *    while it keeps its publish date;
 *  - a tag whose posts are all of those is not found (404), as is a tag nobody
 *    made, and the blog links neither;
 *  - a post's own page links only its tags that have a page.
 *
 * The pages are rendered in a child process, signed out.
 *
 * Run: php tests/run.php db --filter=blog_lists
 *
 * @version 1.1 - a tag's page in each theme that has its own
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/page.php');
harness_boot();
harness_set_setting_mem('email_dry_run', '1');

if (!PluginHelper::isPluginActive('joinery_blog')) {
	section('Tags on the blog');
	harness_skip('joinery_blog active', 'the plugin is off on this deployment');
	harness_finish();
	return;
}

$run = bin2hex(random_bytes(3));
$author = make_user('BtagAuthor');
$post = function (string $name, array $tags, array $fields = array()) use ($author, $run): Post {
	$post = new Post(NULL);
	$set = $fields + array('pst_title' => harness_fixture_name($name . $run), 'pst_link' => 'harnesstest-tags-' . $name . '-' . $run, 'pst_body' => '<p>Body</p>',
		'pst_usr_user_id' => $author->key, 'pst_is_published' => true, 'pst_is_on_homepage' => true, 'pst_published_time' => gmdate('Y-m-d H:i:s'));
	foreach ($set as $field => $value) $post->set($field, $value);
	$post->save();
	$post->load();
	harness_register_model('Post', $post->key);
	Group::AddMemberBulkByName($post->key, $tags, 'post_tag');
	foreach ($tags as $tag) harness_register_model('Group', Group::get_by_name($tag, 'post_tag')->key);
	return $post;
};
$tag = array();
foreach (array('shown', 'withdrawn', 'unlisted', 'deleted') as $name) $tag[$name] = 'harnesstest ' . $name . ' ' . $run;
$shown = $post('shown', array($tag['shown']));
$withdrawn = $post('withdrawn', array($tag['shown'], $tag['withdrawn']), array('pst_is_published' => false, 'pst_is_pinned' => true));
$unlisted = $post('unlisted', array($tag['shown'], $tag['unlisted']), array('pst_is_on_homepage' => false, 'pst_is_pinned' => true));
$deleted = $post('deleted', array($tag['shown'], $tag['deleted']), array('pst_is_pinned' => true));
$deleted->soft_delete();
$untagged = $post('untagged', array());

$child = PathHelper::getIncludePath('tests/integration/fixtures/route_in_child.php');
$get = function (string $path, string $theme = 'default') use ($child): array {
	$proc = proc_open(harness_child_php() . ' ' . implode(' ', array_map('escapeshellarg', array($child, 'route', $path, 'blog_active=1', 'alternate_homepage=/welcome', 'theme_template=' . $theme))), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	proc_close($proc);
	return array(preg_match('/CHILD_STATUS=(\d+)/', $err, $m) ? (int)$m[1] : 0, $out);
};

section("A tag's page lists what the blog lists");
list($status, $page) = $get(Post::tagUrl($tag['shown']));
check($status === 200 && strpos($page, $shown->get('pst_title')) !== false, 'a listed post is on it', (string)$status);
foreach (array('withdrawn' => 'an unpublished', 'unlisted' => 'an unlisted', 'deleted' => 'a deleted') as $name => $what) {
	check(strpos($page, harness_fixture_name($name . $run)) === false, "$what post is not");
	list($status) = $get(Post::tagUrl($tag[$name]));
	check($status === 404, "a tag with only $what post is not found", (string)$status);
}
list($status) = $get(Post::tagUrl('harnesstest nobody made ' . $run));
check($status === 404, 'nor is a tag nobody made', (string)$status);

foreach (array('galactictribune-html5', 'phillyzouk-html5', 'jeremytunnell-html5') as $theme) {
	if (!is_dir(PathHelper::getIncludePath('theme/' . $theme))) {
		harness_skip($theme, 'theme not on this deployment');
		continue;
	}
	list($status, $page) = $get(Post::tagUrl($tag['shown']), $theme);
	// What the page lists: a theme's side column may name other posts below it.
	$list = (string)preg_replace('/<h3>Latest Posts.*/s', '', $page);
	check($status === 200 && strpos($list, $shown->get('pst_title')) !== false && strpos($list, $untagged->get('pst_title')) === false,
		"$theme: a tag's page lists its posts and no other", (string)$status);
	list($status) = $get(Post::tagUrl('harnesstest nobody made ' . $run), $theme);
	check($status === 404, "$theme: a tag nobody made is not found", (string)$status);
}

section('and only a tag with a page is linked');
foreach (array('default', 'galactictribune-html5') as $theme) {
	if ($theme !== 'default' && !is_dir(PathHelper::getIncludePath('theme/' . $theme))) {
		harness_skip($theme, 'theme not on this deployment');
		continue;
	}
	list($status, $page) = $get(PluginAreas::areaPath('joinery_blog', 'blog'), $theme);
	$linked = array_keys(array_filter($tag, function ($t) use ($page) { return strpos($page, 'href="' . htmlspecialchars(Post::tagUrl($t)) . '"') !== false; }));
	check($status === 200 && $linked === array('shown'), "$theme: the blog links the tag that has one", $status . ' ' . implode(' ', $linked));
}
list($status, $page) = $get($unlisted->get_url());
$noindex = '/<meta name="robots"[^>]*noindex/i';
check($status === 200 && preg_match($noindex, $page) === 1, 'an unlisted post opens, and asks not to be indexed', (string)$status);
check(preg_match($noindex, $get($shown->get_url())[1]) === 0, 'a listed one does not');
check($status === 200 && strpos($page, Post::tagUrl($tag['shown'])) !== false && strpos($page, Post::tagUrl($tag['unlisted'])) === false,
	"so does a post's own page", (string)$status);

section('No list has a post that is not listed');
$blog = PluginAreas::areaPath('joinery_blog', 'blog');
$lists = array('the blog' => array($blog, 'default'), 'the site directory' => array('/site-directory', 'default'), 'the sitemap' => array('/sitemap.xml', 'default'));
foreach (array('galactictribune-html5', 'phillyzouk-html5', 'jeremytunnell-html5') as $theme) {
	if (!is_dir(PathHelper::getIncludePath('theme/' . $theme))) {
		harness_skip($theme, 'theme not on this deployment');
		continue;
	}
	$lists["$theme: the blog"] = array($blog, $theme);
	$lists["$theme: a post's page"] = array($shown->get_url(), $theme);
	check(preg_match($noindex, $get($unlisted->get_url(), $theme)[1]) === 1 && preg_match($noindex, $get($shown->get_url(), $theme)[1]) === 0,
		"$theme: an unlisted post asks not to be indexed, a listed one does not");
}
if (isset($lists['phillyzouk-html5: the blog']) && PluginHelper::isPluginActive('event_manager')) {
	$lists['phillyzouk-html5: the homepage'] = array('/', 'phillyzouk-html5');
} else {
	harness_skip("phillyzouk's homepage", 'its theme or the event plugin, which it lists events from, is not here');
}
foreach ($lists as $what => list($path, $theme)) {
	list($status, $page) = $get($path, $theme);
	$found = array_keys(array_filter(array('shown' => $shown, 'withdrawn' => $withdrawn, 'unlisted' => $unlisted, 'deleted' => $deleted), function ($p) use ($page) {
		return strpos($page, (string)$p->get('pst_link')) !== false;
	}));
	check($status === 200 && $found === array('shown'), $what, $status . ' ' . implode(' ', $found));
}

harness_finish();
