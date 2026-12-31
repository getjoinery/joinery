<?php
/** @joinery-test
 * name: file_preview
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Reading a stored file in the page: which files offer a preview and an editor
 * (FilePreview), and the words the preview shows (the file_text action).
 *
 *  1. WHAT IS OFFERED. A kind comes from the declared type or the name, since
 *     many files are stored as octet-stream. A deleted, Fortress or somebody
 *     else's Private file offers none. Drive's listing carries the kind, and
 *     the exports a sync client reads do not.
 *  2. THE GATE. A file's words are exactly as private as the file: whoever may
 *     download it may read them, and a stranger gets the answer a missing file
 *     gives.
 *  3. PRIVATE FILES. Shut, the action answers content_locked; open, the words.
 *  4. THE PENCIL. An admin looking at a member's file is offered no editor.
 *  5. THE TEXT EDITOR. It is offered for what is text by both type and name, to
 *     somebody who may write the file, up to its size limit.
 *
 * Run: php tests/functional/drive/file_preview_test.php
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/../../lib/logic.php');
harness_boot();
require_once(__DIR__ . '/../../lib/vault_fixtures.php');
$window_ok = vault_ensure_session(); // before any output

require_once(PathHelper::getIncludePath('logic/file_text_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_list_logic.php'));
VaultUnlock::loadConsumerBootstraps(); // DriveSealed loads only through the loader

$made_files = array();
harness_defer(function () use (&$made_files) {
	foreach ($made_files as $fid) {
		if (File::check_if_exists((int)$fid)) { (new File((int)$fid, TRUE))->permanent_delete(); }
	}
});

$owner    = make_user('fprev_owner');
$stranger = make_user('fprev_stranger');
$admin    = make_user('fprev_admin', 10);
$session  = SessionControl::get_instance();
harness_defer(function () use ($session) { $session->clear_api_user(); });

function fprev_file(string $bytes, string $title, int $owner_id, array $extra = array()): File {
	global $made_files;
	$f = File::createFromBytes($bytes, $title, 'application/octet-stream', $owner_id,
		array_merge(array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE), $extra));
	$made_files[] = $f->key;
	return $f;
}
/** file_text as $user asks it. */
function fprev_text($user, int $file_id): LogicResult {
	SessionControl::get_instance()->set_api_user($user->key);
	return file_text_logic(array('file_id' => $file_id));
}

// ---------------------------------------------------------------------------
section('what a type and a name can be shown as');

foreach (array(
	array('application/pdf', 'x', 'pdf'),
	array('application/octet-stream', 'Invoice.PDF', 'pdf'),
	array('application/octet-stream', 'Paper.docx', 'text'),
	array('text/plain', 'notes', 'text'),
	array('image/svg+xml', 'logo.svg', 'text'),
	array('image/png', 'x', 'image'),
	array('application/octet-stream', 'photo.JPG', 'image'),
	array('application/octet-stream', 'vault.kdbx', null),
	array('video/mp4', 'clip.mp4', null),
	array(null, '', null),
) as $case) {
	$got = FilePreview::kindFor($case[0], $case[1]);
	check($got === $case[2], var_export($case[0], true) . ' named "' . $case[1] . '" is ' . var_export($case[2], true), var_export($got, true));
}

section('what a type and a name can be edited as');

foreach (array(
	array('text/plain', 'notes.txt', 'text'),
	array('text/plain', 'notes', 'text'),
	array('application/octet-stream', 'README.md', 'markdown'),
	array('text/plain', 'readme.markdown', 'markdown'),
	array('text/markdown', 'x', 'markdown'),
	array('text/html', 'page.html', 'text'),
	array('application/octet-stream', 'script.py', 'text'),
	array('application/octet-stream', '.env', 'text'),
	array('application/octet-stream', 'Makefile', 'text'),
	array('image/svg+xml', 'logo.svg', 'text'),
	array('text/plain', 'Paper.docx', null),
	array('application/pdf', 'notes.txt', null),
	array('application/rtf', 'letter.rtf', null),
	array('image/png', 'x.png', null),
	array('application/octet-stream', 'vault.kdbx', null),
	array(null, '', null),
) as $case) {
	$got = FilePreview::editorFor($case[0], $case[1]);
	check($got === $case[2], var_export($case[0], true) . ' named "' . $case[1] . '" is edited as ' . var_export($case[2], true), var_export($got, true));
}

// ---------------------------------------------------------------------------
section('Drive\'s listing carries it, a sync client\'s exports do not');

$words = "Net 30 days.\nAmount due: 1,250.00\n";
$note  = fprev_file($words, 'terms.txt', (int)$owner->key);
$blob  = fprev_file(random_bytes(64), 'vault.kdbx', (int)$owner->key);

$session->set_api_user($owner->key);
$listed = array();
foreach (drive_list_logic(array('view' => 'mine'))->data['items'] ?? array() as $it) { $listed[$it['id']] = $it; }
check(($listed[$note->key]['preview_kind'] ?? null) === 'text', 'a text file is listed with preview_kind text');
check(isset($listed[$blob->key]) && !array_key_exists('preview_kind', $listed[$blob->key]), 'a file nothing here can show carries none');
check(($listed[$note->key]['text_editor'] ?? null) === 'text' && !array_key_exists('text_editor', $listed[$blob->key]), 'and with the text editor, which the other is not');
$export = DriveHelper::file_export($note, null, null, null, false);
check(!array_key_exists('preview_kind', $export) && !array_key_exists('text_editor', $export), 'the bulk sync export is unchanged');

// ---------------------------------------------------------------------------
section('the words, and who may read them');

$r = fprev_text($owner, (int)$note->key);
check(!$r->error && ($r->data['status'] ?? '') === 'ok' && trim((string)$r->data['text']) === trim($words),
	'the owner reads the words', json_encode($r->data));
check(($r->data['size_bytes'] ?? 0) === strlen($words) && $r->data['truncated'] === false, 'with the file\'s size, and not cut short');

$r = fprev_text($stranger, (int)$note->key);
$missing = fprev_text($stranger, 2147483000);
check((string)$r->error !== '' && empty($r->data['text']), 'a stranger is refused');
check($r->error === $missing->error, 'in the words a file that is not there gets', $r->error . ' / ' . $missing->error);

$r = fprev_text($admin, (int)$note->key);
check(($r->data['status'] ?? '') === 'ok', 'an admin, who may download it, may read it');

$grant = new FileAccessGrant(NULL);
$grant->set('fga_entity_type', DriveHelper::ENTITY_FILE);
$grant->set('fga_entity_id', $note->key);
$grant->set('fga_usr_user_id', $stranger->key);
$grant->set('fga_role', 'viewer');
$grant->set('fga_granted_by_user_id', $owner->key);
$grant->save();
harness_register_row('fga_file_access_grants', 'fga_file_access_grant_id', (int)$grant->key);
$r = fprev_text($stranger, (int)$note->key);
check(($r->data['status'] ?? '') === 'ok', 'and so may somebody it is shared with');

// ---------------------------------------------------------------------------
section('the text editor is for somebody who may write the file');

$editor = function (File $f, $user) { return FilePreview::editorForFile(new File($f->key, TRUE), (int)$user->key); };
check($editor($note, $owner) === 'text', 'its owner');
check($editor($note, $stranger) === null, 'not somebody it is shared with to look at');
$grant->set('fga_role', 'editor');
$grant->save();
check($editor($note, $stranger) === 'text', 'but somebody it is shared with to edit');
$grant->set('fga_role', 'viewer');
$grant->save();
check($editor($note, $admin) === null, 'and not an admin, whose look is a look');
$other = fprev_file('an attachment', 'attached.txt', (int)$owner->key, array('fil_source' => File::SOURCE_USER_UPLOAD));
check($editor($other, $owner) === null, 'a file that is not in Drive is not edited: a save is a new version, which only Drive keeps');
$long = fprev_file(str_repeat('x', 100), 'long.txt', (int)$owner->key);
check(FilePreview::editorForFile($long, (int)$owner->key, FilePreview::EDIT_MAX_BYTES) === 'text'
	&& FilePreview::editorForFile($long, (int)$owner->key, FilePreview::EDIT_MAX_BYTES + 1) === null, 'nor one over the limit');

$r = fprev_text($owner, (int)$blob->key);
check(($r->data['previewable'] ?? null) === false && (string)$r->data['reason'] !== '', 'a file with no words says so');

$huge = fprev_file('x', 'huge.txt', (int)$owner->key);
DbConnector::get_instance()->get_db_link()->prepare('UPDATE fbb_file_blobs SET fbb_size_bytes = ? WHERE fbb_file_blob_id = ?')
	->execute(array(FilePreview::MAX_BYTES + 1, (int)$huge->get('fil_fbb_file_blob_id')));
$r = fprev_text($owner, (int)$huge->key);
check(($r->data['status'] ?? '') === 'too_large', 'a file over the limit is refused from its recorded size');

$cut = fprev_file('the whole of it', 'cut.txt', (int)$owner->key);
file_put_contents($cut->get_filesystem_path('original'), 'the whole');
check((new File($cut->key, TRUE))->read_plain_bytes() === null, 'bytes that are not the length recorded are not read');

$gone = fprev_file('gone', 'gone.txt', (int)$owner->key);
$gone->soft_delete();
$gone = new File($gone->key, TRUE);
check(FilePreview::kindForFile($gone, (int)$owner->key) === null && $editor($gone, $owner) === null, 'a deleted file offers no preview and no editor');
check((string)fprev_text($owner, (int)$gone->key)->error !== '', 'nor its words');

// ---------------------------------------------------------------------------
section('a Private file opens inside its owner\'s unlock window');

$kp = vault_fixture_server_vault((int)$owner->key);
$src = tempnam(sys_get_temp_dir(), 'fprev_');
file_put_contents($src, 'sealed words');
$sealed = DriveSealed::createSealedFile($src, 'diary.txt', 'text/plain', (int)$owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
@unlink($src);
$made_files[] = $sealed->key;

check(FilePreview::kindForFile($sealed, (int)$owner->key) === 'text', 'its owner is offered the preview');
check(FilePreview::kindForFile($sealed, (int)$admin->key) === null, 'an admin is not: their unlock opens nothing of the owner\'s');
check($editor($sealed, $owner) === 'text' && $editor($sealed, $admin) === null, 'and the text editor likewise');
$r = fprev_text($admin, (int)$sealed->key);
check(($r->data['previewable'] ?? null) === false && empty($r->data['content_locked']), 'and is told why, not asked to unlock');

if (!$window_ok) {
	harness_skip('in-window reads', 'no CLI session could be started for an unlock window');
} else {
	VaultUnlock::close((int)$owner->key, 'user');
	$r = fprev_text($owner, (int)$sealed->key);
	check(($r->data['content_locked'] ?? false) === true && !isset($r->data['text']), 'with the vault shut the owner gets content_locked, and no words');
	vault_fixture_open_window((int)$owner->key, $kp['secret'], 'user', array('idle' => null, 'absolute' => null));
	$r = fprev_text($owner, (int)$sealed->key);
	check(($r->data['status'] ?? '') === 'ok' && trim((string)$r->data['text']) === 'sealed words', 'with it open, the words', json_encode($r->data) . $r->error);
	VaultUnlock::close((int)$owner->key, 'user');
	SealedEgressGuard::reset();
}

// ---------------------------------------------------------------------------
section('the buttons a server-drawn page shows');

DriveHelper::resetOpenersForTest();
PluginContracts::useForTest(null, array()); // only what this test registers
harness_defer(function () { DriveHelper::resetOpenersForTest(); PluginContracts::resetForTests(); });
DriveHelper::registerOpener('test_editor', array(
	'label' => 'Open in test editor', 'extensions' => array('docx', 'txt'),
	'url' => function ($file, $uid) { return '/test/edit?file=' . (int)$file->key; },
));

$session->set_api_user($owner->key);
$html = FilePreview::buttons($note, $session);
check(strpos($html, 'data-jy-preview=') !== false && strpos($html, '/test/edit?file=' . (int)$note->key) !== false,
	'the owner gets the eye and the pencil');
$address = function ($html) {
	return preg_match('/data-jy-preview="([^"]*)"/', $html, $m) ? (string)(json_decode(html_entity_decode($m[1], ENT_QUOTES), true)['url'] ?? '') : '';
};
parse_str((string)parse_url($address($html), PHP_URL_QUERY), $signed);
check(!$note->is_public() && $note->verify_signed_request('original', $signed['expires'] ?? null, $signed['sig'] ?? null),
	'a file that is not public is opened by a signed address', $address($html));
$open = fprev_file('open to all', 'open.txt', (int)$owner->key);
$open->set('fil_private', false);
$open->save();
check($open->is_public() && $address(FilePreview::buttons($open, $session)) === $open->get_url('original'), 'a public one by its plain address');
$session->set_api_user($admin->key);
$html = FilePreview::buttons($note, $session);
check(strpos($html, 'data-jy-preview=') !== false && strpos($html, '/test/edit') === false,
	'an admin gets the eye on a member\'s file, and no editor that would refuse them');
$session->set_api_user($stranger->key);
check(strpos(FilePreview::buttons($blob, $session), 'data-jy-preview') === false, 'somebody who may not see a file gets no eye');

// With no opener for it, the pencil is the text editor's.
$readme = fprev_file('# Hi', 'readme.md', (int)$owner->key);
$session->set_api_user($owner->key);
$html = FilePreview::buttons($readme, $session);
$given = preg_match('/data-jy-text-edit="([^"]*)"/', $html, $m) ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : null;
check($given === array('id' => (int)$readme->key, 'name' => $readme->get_name(), 'editor' => 'markdown', 'sealed' => false), 'a file no opener takes gets the text editor\'s pencil', json_encode($given));
preg_match('/data-jy-preview="([^"]*)"/', $html, $m);
check((json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true)['edit']['text'] ?? null) === $given, 'and its preview an Edit that opens the same');
check(strpos(FilePreview::buttons($note, $session), 'data-jy-text-edit') === false, 'one an opener takes keeps the opener\'s');
$session->set_api_user($admin->key);
check(strpos(FilePreview::buttons($readme, $session), 'data-jy-text-edit') === false, 'an admin gets none on a member\'s file');
$tags = FilePreview::editorTags();
check(preg_match('#<template id="jy-text-editor-text">.*<textarea#s', $tags) && preg_match('#<template id="jy-text-editor-markdown">.*data-jy-editor="markdown"#s', $tags)
	&& !preg_match('#<template[^>]*>(?:(?!</template>).)*<(script|link)#s', $tags), 'the page carries a field for each kind, and no script inside one, where it would never load');

$quoted = fprev_file('hi', 'a "quoted" <b>name</b>.txt', (int)$owner->key);
$session->set_api_user($owner->key);
$html = FilePreview::buttons($quoted, $session);
check(strpos($html, '<b>') === false && preg_match('/data-jy-preview="([^"]*)"/', $html, $m)
	&& (json_decode(html_entity_decode($m[1], ENT_QUOTES), true)['name'] ?? '') === $quoted->get_name(),
	'a name goes into the page escaped and comes back whole');

harness_finish();
