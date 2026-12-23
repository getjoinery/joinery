<?php
/** @joinery-test
 * name: admin_links
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/adm/**, public_html/ajax/**, public_html/logic/**, public_html/views/**, public_html/includes/**, public_html/data/**, public_html/plugins/**, public_html/theme/**, public_html/utils/**, public_html/assets/js/**, public_html/admin_menus.json]
 */
/**
 * Every admin page a line of code names is there.
 *
 * An admin page that moves into a plugin takes a new address, and an old one
 * left behind in a link, an email or a redirect answers "not found" to
 * whoever follows it. Read: every address of the form /admin/... or
 * /plugins/NAME/admin/... in the code's own text, comments left out.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** Addresses that are no page: a pattern, a declared route, a template's stem, an example form. */
const ADMIN_LINKS_NOT_PAGES = array(
	'plugins/store/admin/logic/admin_settings_payments_logic.php /admin/admin_settings_payments',   // a pattern a message matches
	'plugins/server_manager/serve.php /admin/server_manager/publish_theme',                         // the route itself
	'includes/MarketplaceClient.php /admin/server_manager/publish_theme',
	'includes/AbstractExtensionManager.php /admin/server_manager/publish_theme',
	'theme/scrolldaddy/views/forms_example.php /admin/admin',
);

/** A PHP file's text with its comments blanked, its lines kept. */
function admin_links_code(string $source): string {
	$code = '';
	foreach (token_get_all($source) as $token) {
		$comment = is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true);
		$code .= $comment ? str_repeat("\n", substr_count($token[1], "\n")) : (is_array($token) ? $token[1] : $token);
	}
	return $code;
}

/** The admin addresses in one text that no file answers: line => address. */
function admin_links_missing(string $code, string $root, int &$seen): array {
	$missing = array();
	// Not one that goes on in a variable, a wildcard or a pattern.
	$address = '#(?<![\w}])(?:/plugins/([a-z0-9_]+))?/admin/([a-z0-9_]+(?:/[a-z0-9_]+)*)(?![\w*/{\[(.$<])#';
	foreach (explode("\n", $code) as $i => $line) {
		preg_match_all($address, $line, $found, PREG_SET_ORDER);
		foreach ($found as list($link, $plugin, $page)) {
			$seen++;
			$parts = explode('/', $page, 2);
			$files = $plugin !== ''
				? array("plugins/$plugin/admin/$page.php", "plugins/$plugin/views/admin/$page.php")
				: array("adm/$page.php", "views/admin/$page.php", "plugins/{$parts[0]}/views/admin/" . ($parts[1] ?? 'index') . '.php');
			if (!array_filter($files, function ($file) use ($root) { return is_file("$root/$file"); })) {
				$missing[$i + 1] = $link;
			}
		}
	}
	return $missing;
}

$root = PathHelper::getBasePath();
$skip = array('tests', 'docs', 'specs', 'vendor', 'cache', 'storage', 'uploads', 'static_files', 'logs', 'node_modules', '.git', 'scaffold');
$files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
	new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
	function ($file) use ($skip) { return !($file->isDir() && in_array($file->getFilename(), $skip, true)); }
));

section('An address no page answers is found');
$seen = 0;
$probe = admin_links_missing(admin_links_code("<?php\n// see /admin/admin_nowhere\n\$a = '/admin/admin_nowhere?id=1';\n\$b = '/plugins/store/admin/admin_nowhere';\n\$c = '/admin/admin_users';"), $root, $seen);
check($probe === array(3 => '/admin/admin_nowhere', 4 => '/plugins/store/admin/admin_nowhere') && $seen === 3,
	'a link is, a comment and a page that is there are not', json_encode(array($probe, $seen)));

section('Every admin page the code names is there');
$seen = 0;
$dead = array();
foreach ($files as $file) {
	if (!in_array($file->getExtension(), array('php', 'js', 'json'), true)) { continue; }
	$path = ltrim(substr($file->getPathname(), strlen(rtrim($root, '/'))), '/');
	$text = (string)file_get_contents($file->getPathname());
	if (!str_contains($text, '/admin/')) { continue; }
	foreach (admin_links_missing($file->getExtension() === 'php' ? admin_links_code($text) : $text, $root, $seen) as $line => $link) {
		if (!in_array("$path $link", ADMIN_LINKS_NOT_PAGES, true)) { $dead[] = "$path:$line names $link"; }
	}
}
check($seen > 1000, 'the code was read', "$seen addresses");
check($dead === array(), 'none leads nowhere', implode("\n", $dead));

harness_finish();
