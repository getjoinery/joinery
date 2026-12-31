<?php
/** @joinery-test
 * name: markdown_preview_doc_links
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The help editor's preview opens links to other docs where the help page
 * does. A link in a doc is written as a file name (api.md); the preview is told
 * which doc is being edited and points such links at the help page, for a core
 * doc and a plugin's. Anyone below superadmin, or a doc that is not there, gets
 * the plain rendering. With own_images the preview fetches no other site's
 * pictures.
 *
 * Run: php tests/run.php db --filter=markdown_preview_doc_links
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
harness_boot();

if (session_id() === '') @session_start();

$preview = function (array $input): string {
	$res = harness_call_logic_ok('logic/markdown_preview_logic.php', 'markdown_preview_logic', $input);
	return (string)$res->data['html'];
};
$sign_in = function (int $permission): void {
	$user = make_user('DocPreview' . $permission, $permission);
	$user->load();
	$_SESSION = array();
	SessionControl::get_instance()->store_session_variables($user);
};
$text = "[API](api.md#authentication) and [store](../plugins/store/docs/overview.md) and [out](https://example.com/x.md)";

section('A superadmin editing a doc');
$sign_in(10);
$html = $preview(array('markdown' => $text, 'doc' => 'routing'));
check(strpos($html, 'href="/admin/admin_help?doc=api#authentication"') !== false, 'a link to another doc opens it, at its heading', $html);
check(strpos($html, 'href="/admin/admin_help?doc=plugin/store/overview"') !== false, 'a link to a plugin doc opens that', $html);
check(strpos($html, 'href="https://example.com/x.md"') !== false, 'a link out of the site is left alone', $html);

$html = $preview(array('markdown' => '[hooks](product_purchase_hooks.md) and [api](../../../docs/api.md)', 'doc' => 'plugin/store/overview'));
check(strpos($html, '?doc=plugin/store/product_purchase_hooks"') !== false, 'in a plugin doc, links start from that plugin\'s docs', $html);
check(strpos($html, '?doc=api"') !== false, 'and reach core docs', $html);

foreach (array('' => 'no doc named', 'no_such_doc' => 'a doc that is not there', '../config' => 'a path', 'plugin' => 'half a key') as $doc => $what) {
	$html = $preview(array('markdown' => $text, 'doc' => $doc));
	check(strpos($html, 'admin_help') === false && strpos($html, 'api.md') !== false, $what . ': the plain rendering', $html);
}

section('The form names the doc');
ob_start();
$fw = new FormWriterV2HTML5('mpdl', array('method' => 'get'));
$fw->textbox('body', 'Body', array('markdownmode' => 'yes', 'preview_doc' => 'plugin/store/overview'));
$field = ob_get_clean();
check(strpos($field, 'data-jy-ed-preview-doc="plugin/store/overview"') !== false, 'the editor carries it');
$threw = false;
ob_start();
try { $fw->textbox('nope', 'Nope', array('preview_doc' => 'api')); } catch (Exception $e) { $threw = true; } finally { ob_end_clean(); }
check($threw, 'preview_doc without markdownmode is refused');
check(strpos((string)file_get_contents(PathHelper::getIncludePath('adm/admin_help_edit.php')), "'preview_doc'   => \$selected_doc") !== false,
	'the help editor passes it');

section('Anyone else');
$sign_in(0);
$html = $preview(array('markdown' => $text, 'doc' => 'routing'));
check(strpos($html, 'admin_help') === false && strpos($html, 'api.md') !== false, 'a member gets the plain rendering', $html);

section('A file somebody else may have written');
$pictures = '![a](https://example.com/seen.png) and ![b](/uploads/b.png)';
$html = $preview(array('markdown' => $pictures, 'own_images' => true));
check(strpos($html, '<img src="https://example.com') === false && strpos($html, 'href="https://example.com/seen.png"') !== false, 'own_images: another site\'s picture is a link, not fetched by being shown', $html);
check(strpos($html, '<img src="/uploads/b.png"') !== false, 'and this site\'s own is drawn', $html);
check(strpos($preview(array('markdown' => $pictures)), '<img src="https://example.com/seen.png"') !== false, 'without it, both are');

$_SESSION = array();
harness_finish();
