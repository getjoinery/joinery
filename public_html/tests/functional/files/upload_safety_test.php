<?php
/** @joinery-test
 * name: upload_safety
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The uploaded-file attack surface, end to end.
 *
 * An upload is the one place where a stranger chooses both the bytes on our
 * disk and the name they land under. Four independent things have to hold, and
 * this test pins each one:
 *
 *   1. The name cannot escape the upload directory, cannot become a hidden or
 *      control-character name, and cannot smuggle a second extension past the
 *      allowlist (UploadHandler::trim_file_name / get_file_name).
 *   2. The extension allowlist is the setting, applied to the *sanitized* name
 *      — not the name the client sent (UploadHandler::validate).
 *   3. The stored type is read from the bytes, never from the client's claimed
 *      Content-Type or extension (File::detect_mime_*).
 *   4. Only genuine raster images render inline; everything else — SVG, HTML,
 *      PDF, unrecognized binary — is forced to download
 *      (File::is_inline_safe_type, and the pre-boot backstop in
 *      RouteHelper::serveStaticFile that serves public uploads without the
 *      File model).
 *
 * Plus two invariants beneath them: neither directory that receives uploaded
 * bytes is inside the document root, and no stored name ends in an executable
 * extension (File::_mint_unique_name), whichever path the bytes came by.
 *
 * The blob/refcount layer underneath is covered by blob_layer_test.php; this
 * test does not re-cover it.
 *
 * Run:  php tests/functional/files/upload_safety_test.php
 *
 * @version 1.9 - a file for anyone signed in lies in the folder behind the gate
 * @version 1.8 - the download name keeps an extension the stored name carries inside it
 * @version 1.7 - the upload branch sends its body through sendFileBody (Range)
 * @version 1.6 - the static route answers an upload by the upload rule; a photo is named for its detected type;
 *   ico and bmp show in place (reviewer2 B7, B8, N1)
 * @version 1.5 - a public upload is typed by its stored name on the fast path; xml is not a kept extension;
 *   the entity photo upload takes plain images only (reviewer2 B1)
 * @version 1.4 - the admin uploader's reply carries the stored file's own address
 * @version 1.3 - the allowed_upload_extensions setting cannot change a minted name; it is the member tools' list
 *   (File::member_upload_allowed()), and the admin uploader takes any type
 * @version 1.2 - the minted name is inert: an allowlisted extension or .bin, one extension only, sanitized before the check
 * @version 1.1 - the unrecognized-bytes check uses fixed signature-free bytes (random ones
 *   sometimes carried a real signature)
 * @version 1.0
 */

require_once(__DIR__ . '/../../lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('includes/UploadHandler.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('includes/RouteHelper.php'));

/**
 * UploadHandler with initialize() suppressed, exposing the protected name
 * pipeline. Constructing the real class (rather than reimplementing the regex)
 * is the point: these are the methods a POST actually runs.
 */
class UploadSafetyProbe extends UploadHandler
{
    public function __construct(array $options = array()) {
        parent::__construct($options, false);
    }
    public function trim_name($name) {
        return $this->trim_file_name(null, $name, 0, '', 0, null, null);
    }
    public function accepts($name) {
        return (bool) preg_match($this->options['accept_file_types'], $name);
    }
    public function base($path) {
        return $this->basename($path);
    }
}

$settings = Globalvars::get_instance();

// The member file types list is pinned in memory: the accept/refuse checks
// below assume png in and php out, and must not flip with operator
// configuration.
harness_set_setting_mem('allowed_upload_extensions', 'gif,jpeg,jpg,png,avif,webp,pdf,xls,doc,xlsx,docx,mp3,mp4,m4a');
$allowed = $settings->get_setting('allowed_upload_extensions');
$probe = new UploadSafetyProbe(array('accept_file_types' => '/.+$/i'));

$upload_dir = $settings->get_setting('upload_dir');
$fast_dir   = dirname($upload_dir) . '/static_files/uploads';

// A real 1x1 PNG — the only way to prove "detected from the bytes" is to hand
// the detector bytes that disagree with the name. This run's own bytes, so it
// never dedups onto a blob the box already holds.
$PNG_BYTES = harness_unique_png();

$owner = make_user('upload_safety', 5);

/** Ingest bytes under a display name and register the row for teardown. */
function ingest($bytes, $display_name, $claimed_type, $owner_id, array $restrictions = array()) {
    $file = File::createFromBytes($bytes, $display_name, $claimed_type, $owner_id, $restrictions);
    harness_register_model('File', $file->key);
    return $file;
}

// ---------------------------------------------------------------------------
section('Name sanitization: the landing name cannot escape or hide');

// Every one of these must come back with no path separator at all. A name that
// still contains one would let the upload land outside upload_dir.
$traversal = array(
    '../../evil.png',
    '....//....//evil.png',
    '/etc/cron.d/evil.png',
    'a/b/c/evil.png',
    'x.png/../../y.png',
);
foreach ($traversal as $hostile) {
    $clean = $probe->trim_name($hostile);
    check(strpos($clean, '/') === false, 'no separator survives: ' . $hostile, 'got: ' . $clean);
    check($clean !== '' && $clean[0] !== '.', 'result is not a dotfile: ' . $hostile, 'got: ' . $clean);
}
check($probe->trim_name('../../evil.png') === 'evil.png', 'traversal reduces to the bare name');

// A leading dot would create a hidden file; ".htaccess" would be a directive
// file if it ever landed somewhere Apache reads.
check($probe->trim_name('.htaccess') === 'htaccess', 'leading dot stripped from .htaccess');
check($probe->trim_name('...hidden.png') === 'hidden.png', 'repeated leading dots stripped');

// Empty / all-punctuation names get a generated name rather than an empty path.
foreach (array('', '.', '..', '   ') as $empty) {
    $clean = $probe->trim_name($empty);
    check($clean !== '', 'empty-ish name gets a generated name: ' . var_export($empty, true), 'got: ' . $clean);
    check(strpos($clean, '/') === false, 'generated name has no separator: ' . var_export($empty, true));
}

// Interior whitespace is normalized, so a name cannot carry a newline into a
// header or a log line.
check($probe->trim_name('a b c.png') === 'a_b_c.png', 'spaces become underscores');
check(strpos($probe->trim_name("evil\n.png"), "\n") === false, 'newline does not survive');
check(strpos($probe->trim_name("evil\r\n.png"), "\r") === false, 'carriage return does not survive');

// ---------------------------------------------------------------------------
section('Name sanitization: control characters cannot reach the filesystem');

// A NUL in the middle of a name is the dangerous case, because it is invisible
// to every check in the pipeline: is_file() reports false for a NUL path, so
// the name looks unused, and then move_uploaded_file() rejects it with a
// ValueError. Without stripping, an upload named "evil\0.png" is an unhandled
// fatal triggered by a value the client fully controls.
foreach (array("evil\x00.png", "ev\x00il.png", "evil.p\x00ng") as $nul_name) {
    $clean = $probe->trim_name($nul_name);
    check(strpos($clean, "\x00") === false, 'NUL stripped from ' . addcslashes($nul_name, "\0"), 'got: ' . addcslashes($clean, "\0"));
}
foreach (array("evil\x01.png", "evil\x1f.png", "evil\x7f.png") as $ctrl_name) {
    $clean = $probe->trim_name($ctrl_name);
    check(preg_match('/[\x00-\x1f\x7f]/', $clean) === 0, 'control char stripped from ' . addcslashes($ctrl_name, "\0..\37\177"), 'got: ' . addcslashes($clean, "\0..\37\177"));
}

// The reason this matters, stated as the property that must hold: whatever the
// pipeline returns must be a name the filesystem will actually accept.
$landing = $probe->trim_name("evil\x00.png");
$probe_path = sys_get_temp_dir() . '/upload_safety_' . bin2hex(random_bytes(4)) . '_' . $landing;
$wrote = false;
try {
    $wrote = (file_put_contents($probe_path, 'x') !== false);
} catch (Throwable $e) {
    $wrote = false;
}
check($wrote, 'the sanitized name is a writable path (no ValueError)');
@unlink($probe_path);

// ---------------------------------------------------------------------------
section('The uploader collapses a double extension; an admin uploads any type');

check($probe->trim_name('evil.php.png') === 'evil-php.png', 'double extension collapsed to one');
check($probe->trim_name('shell.phtml.png') === 'shell-phtml.png', 'phtml double extension collapsed');
// The admin uploader names no file types (the stored name is inert whatever
// arrives: see the minted-name checks below).
$admin_logic = (string)file_get_contents(PathHelper::getIncludePath('adm/logic/admin_file_upload_process_logic.php'));
check(strpos($admin_logic, "'accept_file_types' => '/.+$/i'") !== false && strpos($admin_logic, 'allowed_upload_extensions') === false,
    'the admin uploader accepts any file name and does not read the member list');
check(strpos($admin_logic, "\$thisfile->url = \$file->get_url('original', 'full');") !== false && strpos($admin_logic, 'unset($thisfile->deleteUrl') !== false,
    "the uploader's reply names the stored file, not the uploaded name");

// ---------------------------------------------------------------------------
section('Member tools take only the listed file types');

// What a member may attach to a message, a forum post or a board card is the
// allowed_upload_extensions setting, read by File::member_upload_allowed().
check(File::member_upload_allowed('photo.png'), 'a listed type is accepted');
check(File::member_upload_allowed('UPPER.PNG'), 'an uppercase extension is accepted');
check(File::member_upload_allowed('evil.php.png'), 'the last extension is the one that counts');
foreach (array('evil.php', 'UPPER.PHP', '.htaccess', 'no_extension', 'evil.png.php', 'page.html', 'tool.exe', 'notes.psd', '') as $refused) {
    check(!File::member_upload_allowed($refused), 'refused: ' . json_encode($refused));
}
// Every extension the setting names must actually pass — a stray space in the
// setting would silently disable one, and nothing else would say so.
foreach (File::member_upload_extensions() as $ext) {
    check(File::member_upload_allowed('sample.' . $ext), 'configured extension is accepted: ' . $ext);
}
harness_set_setting_mem('allowed_upload_extensions', ' png , pdf,');
check(File::member_upload_extensions() === array('png', 'pdf'), 'spaces and an empty entry in the setting are ignored');
check(File::member_upload_allowed('a.pdf') && !File::member_upload_allowed('a.jpg'), 'the setting, not a fixed list, decides');
harness_set_setting_mem('allowed_upload_extensions', $allowed);
foreach (array('plugins/forum/includes/ForumUploads.php', 'plugins/boards/includes/BoardsUploads.php',
        'plugins/messenger/includes/MessengerUploads.php') as $tool) {
    check(strpos((string)file_get_contents(PathHelper::getIncludePath($tool)), 'File::member_upload_allowed(') !== false,
        $tool . ' asks the member rule');
}

// ---------------------------------------------------------------------------
section('Stored type is read from the bytes, not from the client');

// Each case hands the ingestion path a name and a Content-Type that both lie.
// The stored fil_type must describe the bytes.
$lies = array(
    'php source as .png'  => array($PNG_BYTES === '' ? 'x' : "<?php system(\$_GET['c']); ?>", 'photo.png', 'image/png', 'text/x-php'),
    'html as .gif'        => array("<html><script>alert(1)</script></html>", 'photo.gif', 'image/gif', 'text/html'),
    'svg as .png'         => array('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'photo.png', 'image/png', 'image/svg+xml'),
);
foreach ($lies as $label => $case) {
    list($bytes, $name, $claimed, $expected) = $case;
    $file = ingest($bytes, $name, $claimed, $owner->key);
    check($file->get('fil_type') === $expected, "$label: stored type is $expected", 'got: ' . $file->get('fil_type'));
    check($file->get('fil_type') !== $claimed, "$label: the claimed type was not believed");
    check(!$file->is_image(), "$label: not treated as an image");
}

// The converse: honest bytes with a dishonest claim are still read correctly,
// so detection is not merely "distrust the client" but actual detection.
$real_png = ingest($PNG_BYTES, 'notes.txt', 'text/plain', $owner->key);
check($real_png->get('fil_type') === 'image/png', 'real PNG detected despite a .txt name and text/plain claim', 'got: ' . $real_png->get('fil_type'));
check($real_png->is_image(), 'real PNG is treated as an image');

// Unrecognized bytes fail closed to the sentinel rather than to something
// renderable. Fixed bytes, not random ones: a random prefix now and then
// carries a real signature ("MZ" reads as a DOS executable) and the check
// would fail on a correct detector.
$junk = ingest(str_repeat("\x01\x7f\x03\x19\xfe\x02\x88\x10", 8), 'thing.png', 'image/png', $owner->key);
check(in_array($junk->get('fil_type'), array('application/octet-stream', 'application/x-empty'), true),
    'unrecognized bytes store a fail-closed type', 'got: ' . $junk->get('fil_type'));
check(!$junk->is_image(), 'unrecognized bytes are not an image');

// ---------------------------------------------------------------------------
section('Inline rendering is an allowlist of raster images');

$inline_yes = array('image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif');
foreach ($inline_yes as $mime) {
    check(File::is_inline_safe_type($mime), "inline allowed: $mime");
}
// The types that must never render inline from our origin. SVG and HTML carry
// script; the rest are simply not images.
$inline_no = array(
    'image/svg+xml', 'text/html', 'text/xml', 'application/xml',
    'application/xhtml+xml', 'application/pdf', 'text/x-php',
    'application/octet-stream', 'text/plain', '', 'image/pngx', 'image/',
);
foreach ($inline_no as $mime) {
    check(!File::is_inline_safe_type($mime), 'inline refused: ' . var_export($mime, true));
}
check(!File::is_inline_safe_type(null), 'inline refused: null');

// Case and a charset parameter must not defeat the match, or a legitimate image
// would be forced to download.
check(File::is_inline_safe_type('IMAGE/PNG'), 'allowlist is case-insensitive');
check(File::is_inline_safe_type('image/png; charset=binary'), 'a charset parameter is tolerated');
check(File::is_inline_safe_type('  image/png  '), 'surrounding whitespace is tolerated');
// Substring tricks must not match, since the check is membership, not strpos.
check(!File::is_inline_safe_type('text/html; x=image/png'), 'a parameter cannot smuggle an allowed type');

// ---------------------------------------------------------------------------
section('The pre-boot backstop refuses to serve executables');

// Public uploads are served before the File model is loaded, so
// serveStaticFile carries its own floor. It must never serve a .php file,
// whatever else is true about the request.
$php_path = $upload_dir . '/upload_safety_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($php_path, "<?php echo 'executed'; ?>");
ob_start();
$served = RouteHelper::serveStaticFile($php_path);
$body = ob_get_clean();
check($served === false, 'serveStaticFile refuses a .php file');
check(strpos($body, 'executed') === false, 'the php file was neither executed nor echoed');
@unlink($php_path);

// A directory and a missing path are refused rather than fataling.
check(RouteHelper::serveStaticFile($upload_dir) === false, 'serveStaticFile refuses a directory');
check(RouteHelper::serveStaticFile($upload_dir . '/does_not_exist_' . bin2hex(random_bytes(4)) . '.png') === false,
    'serveStaticFile refuses a missing path');

// The dangerous-inline set this path forces to download. getMimeType is
// extension-driven here (the File model is deliberately absent), so the check
// is that the extension mapping lands on a type the backstop then refuses to
// render inline.
foreach (array('svg' => 'image/svg+xml', 'html' => 'text/html', 'htm' => 'text/html', 'xml' => 'text/xml') as $ext => $expected_mime) {
    $mime = RouteHelper::getMimeType('sample.' . $ext);
    check($mime === $expected_mime, "getMimeType maps .$ext to $expected_mime", 'got: ' . $mime);
    check(!File::is_inline_safe_type($mime), ".$ext is not inline-safe under the model's allowlist either");
}

// ---------------------------------------------------------------------------
section('A public upload is typed by its stored name, never by its content');

// The fast path serves a public upload before the File model loads. Typing it
// by content called a file of JavaScript stored as x.bin (or x.md)
// application/javascript, and served in place from the site's own origin that
// is a script the site's script policy trusts. The type comes from the name.
$hdr = function ($name) { return implode("\n", RouteHelper::uploadedFileHeaders('/x/' . $name)); };
foreach (array('payload_ab12cd34.bin', 'notes_ab12cd34.md', 'data_ab12cd34.json', 'page_ab12cd34.txt', 'sheet_ab12cd34.csv', 'archive.zip', 'noextension') as $name) {
    $h = $hdr($name);
    check(strpos($h, 'Content-type: application/octet-stream') !== false && strpos($h, 'Content-Disposition: attachment') !== false,
        $name . ' is a download of unnamed bytes', $h);
}
foreach (array('a.jpg' => 'image/jpeg', 'a.PNG' => 'image/png', 'a.webp' => 'image/webp', 'a.gif' => 'image/gif', 'a.avif' => 'image/avif',
        'a.mp4' => 'video/mp4', 'a.mp3' => 'audio/mpeg', 'a.pdf' => 'application/pdf', 'favicon.ico' => 'image/x-icon', 'a.bmp' => 'image/bmp') as $name => $type) {
    $h = $hdr($name);
    check(strpos($h, 'Content-type: ' . $type) !== false && strpos($h, 'attachment') === false, $name . ' is shown in place as ' . $type, $h);
}
$h = $hdr('logo.svg');
check(strpos($h, 'Content-type: image/svg+xml') !== false && strpos($h, 'Content-Disposition: attachment') !== false && strpos($h, 'Content-Security-Policy: sandbox') !== false,
    'an SVG is typed for an <img> and handed over as a sandboxed download', $h);
foreach (array('a.bin', 'a.jpg', 'a.svg') as $name) {
    check(strpos($hdr($name), 'X-Content-Type-Options: nosniff') !== false, $name . ' is served with sniffing off');
}
foreach (RouteHelper::UPLOADED_INLINE_TYPES as $ext => $type) {
    check(!preg_match('#javascript|ecmascript|html|xml|css|json|text/#i', $type), 'no in-place type is one a browser runs or styles with: ' . $ext, $type);
}
check(strpos($hdr("a\"b\r\nX-Evil: 1.zip"), "\r") === false && strpos($hdr("a\"b\r\nX-Evil: 1.zip"), 'filename="ab') !== false, 'a name cannot break out of its header');
$route_src = (string)file_get_contents(PathHelper::getIncludePath('includes/RouteHelper.php'));
check(preg_match('/self::serveStaticFile\(\$real_path, 43200, \[\], false, true\);/', $route_src) === 1, 'the /uploads/ fast path asks for the upload rule');
check(preg_match('/if \(\$uploaded\) \{.*?uploadedFileHeaders\(\$file_path\).*?self::sendFileBody\(\$file_path, [^;]*\);\s*return true;\s*\}\s*\/\/ Set content type\s*\$content_type = self::getMimeType/s', $route_src) === 1,
    'and an upload is answered before the content is ever asked for its type');
// A stored name never ends in xml: an XHTML document in one runs as a page
// wherever a web server serves it by extension.
$m = (new ReflectionMethod('File', '_mint_unique_name'))->invoke(null, 'doc.xml');
check(substr($m, -4) === '.bin', 'an .xml name lands as .bin', $m);
// The other door to the same files: the static route, on a host whose web
// server hands /static_files to PHP, answers an upload by the same rule.
check(strpos($route_src, "strpos(\$clean_path, 'static_files/uploads/') === 0") !== false
    && strpos($route_src, 'self::serveStaticFile($file_path, $cache_seconds, $exclude_from_cache, $versioned, $uploaded);') !== false,
    'the static route treats a path under uploads/ as an upload');
// A photo upload makes a public file, so it takes pictures only.
$photos = (string)file_get_contents(PathHelper::getIncludePath('ajax/entity_photos_ajax.php'));
check(preg_match('/File::is_inline_safe_type\(\(string\)\$photo_type\).*?File::createFromUpload\(/s', $photos) === 1,
    'the entity photo upload refuses anything that is not a plain image, before the file is kept');
// And it is stored under a name made from what it is: a picture the browser
// called x.pdf was kept public as a .pdf, and shown as a document.
check(strpos($photos, "'photo.' . \$photo_extensions[strtolower((string)\$photo_type)]") !== false
    && preg_match('/File::createFromUpload\(\s*\$uploaded_file\[.tmp_name.\],\s*(?:\/\/[^\n]*\s*)*\$uploaded_file\[.name.\]/', $photos) !== 1,
    'and names the stored file from the detected type, never from the name the browser sent');

// ---------------------------------------------------------------------------
section('Uploaded bytes never land inside the document root');

// This is the invariant that makes a .php name harmless: an extension the
// allowlist rejects can still reach disk through a non-upload ingestion path
// (an inbound email attachment, say), so the directories themselves must be
// unservable by Apache. The minter's names are inert as well (below); this
// placement is the layer under them.
$docroot = realpath(PathHelper::getBasePath());
check($docroot !== false, 'document root resolves', 'PathHelper::getBasePath()');
foreach (array('upload_dir' => $upload_dir, 'fast-serve dir' => $fast_dir) as $label => $dir) {
    $real = realpath($dir);
    if ($real === false) {
        harness_skip("$label is outside the document root", "$dir does not exist on this host");
        continue;
    }
    check(strpos($real . '/', $docroot . '/') !== 0, "$label is outside the document root", "$real vs $docroot");
}

// And the name itself is inert: whatever a stranger's bytes are called, the
// minted name has one extension and never an executable one, so even a
// directory that someday moved under the document root, or a handler that
// matches any of a name's extensions, would find nothing to run.
$mint = new ReflectionMethod('File', '_mint_unique_name');
$minted = $mint->invoke(null, '../../evil.php');
check(substr($minted, -4) === '.bin' && strpos($minted, 'evil_php') !== false, 'a .php name lands as .bin, keeping its words', 'got: ' . $minted);
// Hostile spellings: characters the sanitizer strips must not turn an
// extension the check never saw into .php (sanitize first, then split), and
// executable shapes nobody listed are inert because the check is an allowlist.
$hostile = array('x.PHTML', 'shell.phar', 'hook.cgi', '.htaccess', 'run.php.', 'run.php!', 'run.php;', 'run.php~',
    "run.ph\x00p", "run.p\x00hp", "run.ph\u{200B}p", '.php;', 'x.php1', 'x.inc', 'x.phpt', 'x.exe');
foreach ($hostile as $exe) {
    $m = $mint->invoke(null, $exe);
    check(substr($m, -4) === '.bin', 'an executable name (' . json_encode($exe) . ') lands as .bin', 'got: ' . $m);
}
$m = $mint->invoke(null, 'quote.txt');
check(substr($m, -4) === '.txt', 'an inert extension is kept', 'got: ' . $m);
$m = $mint->invoke(null, 'a.php.jpg');
check(substr_count($m, '.') === 1 && substr($m, -4) === '.jpg', 'an inner dot becomes an underscore: one extension only', 'got: ' . $m);
$m = $mint->invoke(null, 'Report Q3.pdf');
check(preg_match('/^Report_Q3_[a-z0-9]{8}\.pdf$/', $m) === 1, 'an ordinary name keeps its extension', 'got: ' . $m);
// The setting says what a member may attach. It never names a file on
// disk, so a value that lists an executable or script extension changes nothing.
harness_set_setting_mem('allowed_upload_extensions', 'png,php,js,html,psd');
foreach (array('x.php', 'x.js', 'x.html', 'x.psd') as $listed) {
    $m = $mint->invoke(null, $listed);
    check(substr($m, -4) === '.bin', 'an extension the setting lists (' . $listed . ') still lands as .bin', 'got: ' . $m);
}
harness_set_setting_mem('allowed_upload_extensions', 'png');
$m = $mint->invoke(null, 'Report Q3.pdf');
check(substr($m, -4) === '.pdf', 'an extension the setting leaves out keeps its name on disk', 'got: ' . $m);
harness_set_setting_mem('allowed_upload_extensions', 'gif,jpeg,jpg,png,avif,webp,pdf,xls,doc,xlsx,docx,mp3,mp4,m4a');
check(strpos($minted, '/') === false, 'the minter strips path separators', 'got: ' . $minted);
check(preg_match('/^[A-Za-z0-9._\-]+$/', $minted) === 1, 'the minted name is limited to safe characters', 'got: ' . $minted);
check(strpos($mint->invoke(null, "evil\x00.png"), "\x00") === false, 'the minter strips NUL');

// ---------------------------------------------------------------------------
section('Landing names do not collide with live files or stored blobs');

// Two ingests of the same display name must not produce the same fil_name, or
// the second would take over the first file's URL identity.
$a = ingest($PNG_BYTES, 'shared_name.png', 'image/png', $owner->key);
$b = ingest($PNG_BYTES . "\x00extra", 'shared_name.png', 'image/png', $owner->key);
check($a->get('fil_name') !== $b->get('fil_name'), 'two files sharing a display name get distinct stored names',
    $a->get('fil_name') . ' vs ' . $b->get('fil_name'));
check(File::get_by_name($a->get('fil_name'))->key == $a->key, 'the first file still resolves by its own name');
check(File::get_by_name($b->get('fil_name'))->key == $b->key, 'the second file resolves by its own name');

// ---------------------------------------------------------------------------
section('A private file is not viewable by a stranger');

$stranger = make_user('upload_safety_other', 0);
$private = ingest($PNG_BYTES, 'private.png', 'image/png', $owner->key, array('fil_private' => true));

check(!$private->is_public(), 'a private file is not public');
check($private->is_owned_by($owner->key), 'the owner owns it');
check(!$private->is_owned_by($stranger->key), 'a stranger does not own it');
check(!$private->is_owned_by(0), 'a logged-out user id does not own it');

$public = ingest($PNG_BYTES . 'pub', 'public.png', 'image/png', $owner->key);
check($public->is_public(), 'an unrestricted file is public');

$members = ingest($PNG_BYTES . 'members', 'members.png', 'image/png', $owner->key, array('fil_min_permission' => 0));
$open_dir = realpath(dirname(Globalvars::get_instance()->get_setting('upload_dir')) . '/static_files/uploads');
$lies_open = fn($file) => strpos((string)realpath($file->get_filesystem_path()), $open_dir . '/') === 0;
check($open_dir && $lies_open($public), 'its bytes lie in the folder Apache serves to anyone');
check(!$members->is_public() && is_file($members->get_filesystem_path()) && !$lies_open($members), 'a file for anyone signed in lies behind the gate');
$public->set('fil_min_permission', 0);
$public->save();
check(!$lies_open(new File($public->key, TRUE)), 'and a file set to that later moves there');

section('A file saves under the name its uploader gave it');
$cd = new ReflectionMethod('File', 'content_disposition');
foreach (array(
	array('vault.kdbx', 'vault_kdbx_ab12cd34.bin', 'vault.kdbx', 'an extension stored as .bin under its own name keeps that extension'),
	array('Report.KDBX', 'report_kdbx_ab12cd34.bin', 'Report.KDBX', 'whatever its case'),
	array('evil.exe', 'vault_kdbx_ab12cd34.bin', 'evil.exe.bin', 'a title renamed to another extension gets the stored one'),
	array('My vault', 'vault_kdbx_ab12cd34.bin', 'My vault.bin', 'a title with no extension gets the stored one'),
	array('renamed.txt', 'photo_ab12cd34.jpg', 'renamed.txt.jpg', 'an inert stored extension is still added to a different title'),
) as $c) {
	$f = new File(NULL);
	$f->set('fil_title', $c[0]);
	$f->set('fil_name', $c[1]);
	preg_match('/filename="([^"]*)"/', (string)$cd->invoke($f, 'application/octet-stream'), $m);
	check(($m[1] ?? '') === $c[2], $c[3] . ' (' . $c[0] . ' stored ' . $c[1] . ' saves as ' . $c[2] . ')', $m[1] ?? '');
}

harness_finish();
