<?php
/** @joinery-test
 * name: page_outline
 * tier: safe
 * env: any
 * needs: []
 */

/**
 * PageOutline (includes/PageOutline.php), the outline page_probe returns:
 * a page's text leaves the site only when the site's own code holds that
 * exact text.
 *
 *   - What the code holds: PHP strings, a view's HTML text, the text inside
 *     a string's tags, and the values of settings.json, admin_menus.json and
 *     each plugin.json and theme.json.
 *   - A label the code writes is listed with its kind; what a person wrote,
 *     text built from data, and a long text are held back and counted.
 *   - A link names its address only when the address is one of the site's
 *     own pages, never with its query.
 *   - Content inside <main> is apart from the menus; scripts, styles and
 *     whatever precedes <body> are never read.
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('What the code holds');

$set = array();
PageOutline::addPhp('<?php $a = \'Sync with Filesystem\'; $b = "Mail hostname:"; $c = "Edit {$name}"; ?>'
	. '<h2>Theme Management</h2><?php echo \'<button class="x">Test it</button>\'; ?>', $set);
check(isset($set['Sync with Filesystem']), 'a single-quoted string');
check(isset($set['Mail hostname']), 'a double-quoted string, its trailing colon dropped');
check(isset($set['Theme Management']), 'the text of a view\'s HTML');
check(isset($set['Test it']), 'the text inside a string\'s tags');
check(isset($set['Edit']) && !isset($set['Edit Bob']), 'an interpolated string holds its written words only');
PageOutline::addJson('{"settings":{"x":{"label":"Trust this device for days"}}}', $set);
check(isset($set['Trust this device for days']), 'a manifest\'s values');

$root = PathHelper::getRootDir();
$code = PageOutline::codeTexts($root);
check(isset($code['Sync with Filesystem']), 'the whole tree: a core admin page\'s button');
check(isset($code['Users list']), 'the whole tree: admin_menus.json');

check(PageOutline::normalize("  Reply&nbsp;\n *  ") === 'Reply', 'entities decoded, spaces collapsed, a required mark dropped');

section('The outline of a page');

$code = array('Theme Management' => true, 'Sync with Filesystem' => true, 'Users' => true, 'Name' => true,
	'Mail hostname' => true, 'Save' => true, 'Themes' => true, 'Close' => true, 'Edit' => true, 'Admin' => true);
$pages = array('/admin/admin_themes' => true, '/admin/admin_users' => true);
$html = '<html><head><title>Bob Secret</title></head><body>'
	. '<aside><nav><a href="/admin/admin_users?usr_user_id=7">Users</a><a href="/profile/user/bob">Admin</a></nav></aside>'
	. '<main><h1>Theme Management</h1>'
	. '<a class="btn" href="/admin/admin_themes?action=sync">Sync with Filesystem</a>'
	. '<table><tr><th>Name</th></tr><tr><td>Bob Secret</td></tr><tr><td><a href="/admin/admin_users">Edit Bob</a></td></tr></table>'
	. '<form><label for="h">Mail hostname <span>*</span></label><input name="h" value="mail.bob-secret.example">'
	. '<select><option>bob@secret.example</option></select>'
	. '<input type="submit" value="Save"><button aria-label="Close">x</button></form>'
	. '<script>var s = "Themes";</script>'
	. '<p>' . str_repeat('Users ', 40) . '</p>'
	. '</main></body></html>';
$markup = preg_replace(array('#<!--.*?-->#s', '#(<script\b[^>]*>).*?(</script>)#is'), array('', '$1$2'), $html);
$o = PageOutline::fromMarkup($markup, $code, $pages);
$all = implode("\n", array_merge($o['items'], $o['menus']));

check(in_array('heading: Theme Management', $o['items'], true), 'a heading the code writes is listed');
check(in_array('link: Sync with Filesystem -> /admin/admin_themes', $o['items'], true), 'a link names its page, never its query');
check(in_array('column: Name', $o['items'], true), 'a column header');
check(in_array('label: Mail hostname', $o['items'], true), 'a field label, its required mark dropped');
check(in_array('button: Save', $o['items'], true) && in_array('button: Close', $o['items'], true), 'a submit button and an icon button\'s label');
check(strpos($all, 'Bob') === false && strpos($all, 'secret') === false, 'what a person wrote never appears: a cell, a title, a field value, a choice, a link built from data');
check(strpos($all, 'Themes') === false, 'a script\'s text is never read');
check($o['held_back'] >= 3, 'texts held back are counted (' . $o['held_back'] . ')');
check(in_array('link: Users -> /admin/admin_users', $o['menus'], true), 'the sidebar sits in menus, apart from the page\'s content');
check(in_array('link: Admin', $o['menus'], true), 'a link to a page that is not the site\'s own names no address');

$bare = PageOutline::fromMarkup('<h2>Users</h2><a href="https://elsewhere.example/admin/admin_users">Users</a>', $code, $pages);
check($bare['items'] === array('heading: Users', 'link: Users') && $bare['menus'] === array(),
	'a page with no <main> is all content; an address on another host is never named');

harness_finish();
