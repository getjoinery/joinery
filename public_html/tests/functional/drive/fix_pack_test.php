<?php
/** @joinery-test
 * name: drive_fix_pack
 * tier: db
 * env: dev-only
 * needs: []
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/file_blobs_class.php'));
require_once(PathHelper::getIncludePath('data/folders_class.php'));
require_once(PathHelper::getIncludePath('data/file_uploads_class.php'));
require_once(PathHelper::getIncludePath('data/file_versions_class.php'));
require_once(PathHelper::getIncludePath('data/file_changes_class.php'));
require_once(PathHelper::getIncludePath('data/file_access_grants_class.php'));
require_once(PathHelper::getIncludePath('data/drive_usage_class.php'));
require_once(PathHelper::getIncludePath('data/subscription_tiers_class.php'));
require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
require_once(PathHelper::getIncludePath('logic/drive_folder_create_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_list_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_move_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_trash_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_restore_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_share_sync_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_changes_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_upload_init_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_upload_complete_logic.php'));

$dblink = DbConnector::get_instance()->get_db_link();

$made_files = array(); $made_folders = array();

harness_set_setting_mem('drive_active', '1');

// --- A dedicated small-quota tier so quota boundaries are testable ----------
$tier = new SubscriptionTier(NULL);
$tier->set('sbt_tier_level', 990);
$tier->set('sbt_name', 'drive_fixpack_' . bin2hex(random_bytes(3)));
$tier->set('sbt_display_name', 'Drive FixPack Test Tier');
$tier->set('sbt_features', json_encode(array(
	'drive_storage_bytes'    => 30000,
	'drive_max_file_bytes'   => 20000,
	'drive_versioning_depth' => 3,
)));
$tier->save();
$tier->load();
$tier_group = (int)$tier->get('sbt_grp_group_id');
harness_register_row('sbt_subscription_tiers', 'sbt_subscription_tier_id', $tier->key);
harness_register_row('grp_groups', 'grp_group_id', $tier_group);

function fixpack_enroll($user_id, $group_id) {
	$dblink = DbConnector::get_instance()->get_db_link();
	$ins = $dblink->prepare("INSERT INTO grm_group_members (grm_grp_group_id, grm_foreign_key_id) VALUES (?, ?) RETURNING grm_group_member_id");
	$ins->execute(array((int)$group_id, (int)$user_id));
	harness_register_row('grm_group_members', 'grm_group_member_id', $ins->fetchColumn());
}

/** Create a private Drive-source file owned by $user_id (optionally in a folder). */
function fixpack_file($content, $name, $user_id, $folder_id = 0) {
	global $made_files;
	$f = File::createFromBytes($content, $name, 'application/octet-stream', $user_id, array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
	if ($folder_id) { $f->set('fil_fol_folder_id', $folder_id); $f->save(); }
	$made_files[] = $f->key;
	return $f;
}

/** Simulate a fully-received chunk upload: write the part file and mark it complete. */
function fixpack_fill_upload($raw_token, $content) {
	$up = FileUpload::load_by_token($raw_token);
	$part = $up->part_path();
	$dir = dirname($part);
	if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
	file_put_contents($part, $content);
	$up->set('fup_received_bytes', strlen($content));
	$up->set('fup_update_time', gmdate('Y-m-d H:i:s'));
	$up->save();
}

$ownerA  = make_user('fixowner');
$editorB = make_user('fixeditor');
$viewerC = make_user('fixviewer');
// Deferred steps run last-registered first: files and folders go before their
// owners, so the user teardown never cascades into rows this step still expects.
harness_defer(function () use (&$made_files, &$made_folders) {
	$dblink = DbConnector::get_instance()->get_db_link();
	foreach ($made_files as $fid) { $f = new File((int)$fid, true); if ($f->key) { $f->permanent_delete(); } }
	foreach (array_reverse($made_folders) as $fid) {
		$dblink->prepare("DELETE FROM fga_file_access_grants WHERE fga_entity_type='folder' AND fga_entity_id=?")->execute(array((int)$fid));
		$dblink->prepare("DELETE FROM fol_folders WHERE fol_folder_id=?")->execute(array((int)$fid));
	}
});
fixpack_enroll($ownerA->key, $tier_group);
fixpack_enroll($editorB->key, $tier_group);

$session = SessionControl::get_instance();
$session->set_api_user($ownerA->key);
harness_defer(function () use ($session) { $session->clear_api_user(); });

// ---------------------------------------------------------------------------
section('dedup requires possession: a foreign hash+size never matches');

$secret = 'fixpack-secret-' . bin2hex(random_bytes(16));
$secret_sha = hash('sha256', $secret);
$fileA = fixpack_file($secret, 'secret.bin', $ownerA->key);

// The owner re-initing their own bytes dedups (possession proven by ownership).
$rOwn = drive_upload_init_logic(array('name' => 'secret-copy.bin', 'size_bytes' => strlen($secret), 'sha256' => $secret_sha));
check(($rOwn->data['deduped'] ?? false) === true, 'owner init with own content hash dedups');
if (!empty($rOwn->data['file']['id'])) { $made_files[] = (int)$rOwn->data['file']['id']; }

// A different user presenting the same (stolen) hash+size gets NO dedup — and
// therefore no access to the bytes and no existence signal.
$session->clear_api_user();
$session->set_api_user($editorB->key);
$rForeign = drive_upload_init_logic(array('name' => 'steal.bin', 'size_bytes' => strlen($secret), 'sha256' => $secret_sha));
check(($rForeign->data['deduped'] ?? true) === false, 'foreign hash+size does not dedup (no oracle, no disclosure)');
check(!empty($rForeign->data['upload_token']), 'foreign-hash init falls through to a normal upload');
$upB = FileUpload::load_by_token($rForeign->data['upload_token']);
if ($upB) { $upB->discard(); }

// ---------------------------------------------------------------------------
section('quota is enforced at upload_complete (pre-opened uploads cannot bypass it)');

// Two 18k uploads both pass init under the 30k quota (usage 0 at both inits) —
// completing the second must fail at the storage boundary.
$c1 = str_repeat('a', 18000);
$c2 = str_repeat('b', 18000);
$i1 = drive_upload_init_logic(array('name' => 'q1.bin', 'size_bytes' => 18000));
$i2 = drive_upload_init_logic(array('name' => 'q2.bin', 'size_bytes' => 18000));
check(!empty($i1->data['upload_token']) && !empty($i2->data['upload_token']), 'both uploads open while under quota');

fixpack_fill_upload($i1->data['upload_token'], $c1);
fixpack_fill_upload($i2->data['upload_token'], $c2);

$done1 = drive_upload_complete_logic(array('upload_token' => $i1->data['upload_token']));
check(!empty($done1->data['ok']), 'first complete lands (18k of 30k)');
if (!empty($done1->data['file']['id'])) { $made_files[] = (int)$done1->data['file']['id']; }

$done2 = drive_upload_complete_logic(array('upload_token' => $i2->data['upload_token']));
check($done2->error !== null, 'second complete is rejected at the quota boundary', 'got ' . var_export($done2->error, true));
$up2 = FileUpload::load_by_token($i2->data['upload_token']);
check($up2 !== null, 'rejected upload keeps its pending row (retry after freeing space)');
if ($up2) { $up2->discard(); }
// A refusal that answers the same until something it was asked about changes
// says so (`standing`), so a sync client holds it instead of sending the
// bytes again every pass; one a retry can cure does not.
check(!empty($done2->data['standing']), 'the quota refusal at completion is marked standing');
$i3 = drive_upload_init_logic(array('name' => 'q3.bin', 'size_bytes' => 40000));
check($i3->error !== null && !empty($i3->data['standing']), 'an upload over quota is refused at init, marked standing');
$c4 = 'checksum-' . bin2hex(random_bytes(4));
$i4 = drive_upload_init_logic(array('name' => 'q4.bin', 'size_bytes' => strlen($c4), 'sha256' => hash('sha256', 'something else')));
fixpack_fill_upload($i4->data['upload_token'], $c4);
$done4 = drive_upload_complete_logic(array('upload_token' => $i4->data['upload_token']));
check($done4->error !== null && empty($done4->data['standing']), 'a checksum failure is refused without the mark: a retry can cure it');
check(($done4->data['reason'] ?? '') === 'upload_incomplete', 'a checksum failure says upload_incomplete, so a client sends it again rather than reading a name clash into it');
$up4 = FileUpload::load_by_token($i4->data['upload_token']);
if ($up4) { $up4->discard(); }

// Free B's quota space again for later sections.
$fB1 = new File((int)$done1->data['file']['id'], true);
if ($fB1->key) { $fB1->permanent_delete(); array_pop($made_files); }
DriveUsage::recompute($editorB->key);

// ---------------------------------------------------------------------------
section('editor upload into a shared folder: owned by and billed to the folder owner');

$session->clear_api_user();
$session->set_api_user($ownerA->key);
$rF = drive_folder_create_logic(array('name' => 'FixShared_' . bin2hex(random_bytes(3))));
$sharedF = (int)$rF->data['folder']['id']; $made_folders[] = $sharedF;
drive_share_sync_logic(array('entity_type' => 'folder', 'entity_id' => $sharedF, 'grants' => array($editorB->get('usr_email') => 'editor')));

$usageA_before = DriveUsage::recompute($ownerA->key);

$session->clear_api_user();
$session->set_api_user($editorB->key);
$body = str_repeat('c', 4000);
$iE = drive_upload_init_logic(array('name' => 'from-editor.bin', 'size_bytes' => 4000, 'folder_id' => $sharedF));
check(!empty($iE->data['upload_token']), 'editor can open an upload into the shared folder');
fixpack_fill_upload($iE->data['upload_token'], $body);
$doneE = drive_upload_complete_logic(array('upload_token' => $iE->data['upload_token']));
check(!empty($doneE->data['ok']), 'editor upload completes');
$editor_file_id = (int)$doneE->data['file']['id'];
$made_files[] = $editor_file_id;
check((int)$doneE->data['file']['owner_id'] === (int)$ownerA->key, 'uploaded file is owned by the FOLDER owner, not the editor');

check(DriveUsage::recompute($ownerA->key) === $usageA_before + 4000, 'bytes bill the folder owner');
check(DriveUsage::recompute($editorB->key) === 0, 'the editor is not billed');

// The owner sees the editor's upload in their own folder browse.
$session->clear_api_user();
$session->set_api_user($ownerA->key);
$ownList = drive_list_logic(array('folder_id' => $sharedF));
$own_sees = false;
foreach ($ownList->data['items'] as $it) { if ($it['entity_type'] === 'file' && (int)$it['id'] === $editor_file_id) { $own_sees = true; } }
check($own_sees, 'owner sees the editor-uploaded file in the folder');

// ---------------------------------------------------------------------------
section('grantee browse of a shared folder lists the owner\'s children');

$session->clear_api_user();
$session->set_api_user($editorB->key);
$gList = drive_list_logic(array('folder_id' => $sharedF));
$g_sees = false;
foreach ($gList->data['items'] as $it) { if ($it['entity_type'] === 'file' && (int)$it['id'] === $editor_file_id) { $g_sees = true; } }
check($g_sees, 'grantee browsing the shared folder sees its contents (not an empty listing)');

// ---------------------------------------------------------------------------
section('cross-owner move is rejected (single-owner trees)');

$fileB = fixpack_file('b-own-' . bin2hex(random_bytes(6)), 'b-own.bin', $editorB->key);
$rMove = drive_move_logic(array('entity_type' => 'file', 'entity_id' => (int)$fileB->key, 'parent_id' => $sharedF));
check($rMove->error !== null, 'moving own file into another user\'s folder is rejected');
$fileB->load();
check($fileB->get('fil_fol_folder_id') === null, 'the file stays at its owner\'s root');

// ---------------------------------------------------------------------------
section('an editor cannot move a shared item to the top level (it is the owner\'s)');

$rFileTop = drive_move_logic(array('entity_type' => 'file', 'entity_id' => $editor_file_id, 'parent_id' => 0));
check($rFileTop->error !== null && !empty($rFileTop->data['standing']), 'an editor moving a shared file to the top level is refused, marked standing');
$still = new File($editor_file_id, TRUE);
check((int)$still->get('fil_fol_folder_id') === $sharedF, 'the file stays in the shared folder');
$rEditorTrash = drive_trash_logic(array('entity_type' => 'file', 'entity_id' => $editor_file_id));
check($rEditorTrash->error !== null && !empty($rEditorTrash->data['standing']), 'an editor\'s trash of a shared file is refused, marked standing (trash is the owner\'s)');
$session->clear_api_user();
$session->set_api_user($ownerA->key);
$rSub = drive_folder_create_logic(array('name' => 'FixSharedSub_' . bin2hex(random_bytes(3)), 'parent_id' => $sharedF));
$sharedSub = (int)$rSub->data['folder']['id']; $made_folders[] = $sharedSub;
$session->clear_api_user();
$session->set_api_user($editorB->key);
$rSubTop = drive_move_logic(array('entity_type' => 'folder', 'entity_id' => $sharedSub, 'parent_id' => 0));
check($rSubTop->error !== null, 'an editor moving a shared folder to the top level is refused');
$session->clear_api_user();
$session->set_api_user($ownerA->key);
$rOwnTop = drive_move_logic(array('entity_type' => 'folder', 'entity_id' => $sharedSub, 'parent_id' => 0));
check($rOwnTop->error === null, 'the owner may move it to the top of their Drive');
$session->clear_api_user();
$session->set_api_user($editorB->key);

// ---------------------------------------------------------------------------
section('a folder an editor makes in a shared folder belongs to the folder owner');

$rEditorSub = drive_folder_create_logic(array('name' => 'FixEditorSub_' . bin2hex(random_bytes(3)), 'parent_id' => $sharedF));
check($rEditorSub->error === null, 'an editor may make a folder inside the shared folder');
$editorSub = (int)$rEditorSub->data['folder']['id']; $made_folders[] = $editorSub;
$made = new Folder($editorSub, TRUE);
check((int)$made->get('fol_usr_user_id') === (int)$ownerA->key, 'the new folder is owned by the shared folder\'s owner, not the editor');
$dblink = DbConnector::get_instance()->get_db_link();
$q = $dblink->prepare("SELECT fch_usr_user_id, fch_source_usr_user_id FROM fch_file_changes
	WHERE fch_entity_type = 'folder' AND fch_entity_id = ? AND fch_change_kind = ? ORDER BY fch_file_change_id DESC LIMIT 1");
$q->execute(array($editorSub, FileChange::KIND_CREATED));
$row = $q->fetch(PDO::FETCH_ASSOC);
check($row && (int)$row['fch_usr_user_id'] === (int)$ownerA->key && (int)$row['fch_source_usr_user_id'] === (int)$editorB->key,
	'its creation is recorded against the owner, with the editor as the actor');
$in = implode(',', array_map('intval', $made_folders));
$crossed = (int)$dblink->query("SELECT count(*) FROM fol_folders c JOIN fol_folders p ON p.fol_folder_id = c.fol_parent_folder_id
	WHERE c.fol_folder_id IN ($in) AND c.fol_usr_user_id <> p.fol_usr_user_id")->fetchColumn()
	+ (int)$dblink->query("SELECT count(*) FROM fil_files f JOIN fol_folders p ON p.fol_folder_id = f.fil_fol_folder_id
	WHERE p.fol_folder_id IN ($in) AND f.fil_usr_user_id <> p.fol_usr_user_id")->fetchColumn();
check($crossed === 0, 'nothing in these trees has a parent with another owner');

// ---------------------------------------------------------------------------
section('breadcrumb for a grantee starts at the granted root');

$session->clear_api_user();
$session->set_api_user($ownerA->key);
$rP = drive_folder_create_logic(array('name' => 'FixPrivateParent_' . bin2hex(random_bytes(3))));
$P = (int)$rP->data['folder']['id']; $made_folders[] = $P;
$rC = drive_folder_create_logic(array('name' => 'FixGrantedChild_' . bin2hex(random_bytes(3)), 'parent_id' => $P));
$C = (int)$rC->data['folder']['id']; $made_folders[] = $C;
$fInC = fixpack_file('in-c-' . bin2hex(random_bytes(6)), 'FindMeShared.bin', $ownerA->key, $C);
$fInP = fixpack_file('in-p-' . bin2hex(random_bytes(6)), 'FindMePrivate.bin', $ownerA->key, $P);
drive_share_sync_logic(array('entity_type' => 'folder', 'entity_id' => $C, 'grants' => array($viewerC->get('usr_email') => 'viewer')));

$session->clear_api_user();
$session->set_api_user($viewerC->key);
$cList = drive_list_logic(array('folder_id' => $C));
$crumb_ids = array_map(function ($b) { return (int)$b['id']; }, $cList->data['breadcrumb']);
check($crumb_ids === array($C), 'grantee breadcrumb is cut at the granted folder (private ancestors hidden)', json_encode($crumb_ids));

$pList = drive_list_logic(array('folder_id' => $P));
check($pList->error !== null, 'grantee still cannot browse the private parent');

// ---------------------------------------------------------------------------
section('search spans shared files');

$sFound = drive_list_logic(array('search' => 'FindMeShared'));
$found_shared = false;
foreach ($sFound->data['items'] as $it) { if ((int)$it['id'] === (int)$fInC->key) { $found_shared = true; } }
check($found_shared, 'search finds a file inside a granted folder subtree');

$sPriv = drive_list_logic(array('search' => 'FindMePrivate'));
check(count($sPriv->data['items']) === 0, 'search does not surface the owner\'s ungranted files');

// ---------------------------------------------------------------------------
section('restoring a folder whose parent is still trashed re-roots it');

$session->clear_api_user();
$session->set_api_user($ownerA->key);
$rP2 = drive_folder_create_logic(array('name' => 'FixTrashParent_' . bin2hex(random_bytes(3))));
$P2 = (int)$rP2->data['folder']['id']; $made_folders[] = $P2;
$rC2 = drive_folder_create_logic(array('name' => 'FixTrashChild_' . bin2hex(random_bytes(3)), 'parent_id' => $P2));
$C2 = (int)$rC2->data['folder']['id']; $made_folders[] = $C2;
$fInC2 = fixpack_file('in-c2-' . bin2hex(random_bytes(6)), 'c2file.bin', $ownerA->key, $C2);

drive_trash_logic(array('entity_type' => 'folder', 'entity_id' => $C2)); // child first (independent trash)
drive_trash_logic(array('entity_type' => 'folder', 'entity_id' => $P2)); // then the parent
$rRestore = drive_restore_logic(array('entity_type' => 'folder', 'entity_id' => $C2));
check(!empty($rRestore->data['ok']), 'restore succeeds');
$c2row = new Folder($C2, true);
check($c2row->get('fol_delete_time') === null, 'restored folder is live');
check($c2row->get('fol_parent_folder_id') === null, 'restored folder re-rooted away from its still-trashed parent');
$rootList = drive_list_logic(array());
$c2_visible = false;
foreach ($rootList->data['items'] as $it) { if ($it['entity_type'] === 'folder' && (int)$it['id'] === $C2) { $c2_visible = true; } }
check($c2_visible, 'restored folder is visible at the root (not lost in limbo)');
$fInC2->load();
check($fInC2->get('fil_delete_time') === null, 'its file came back with it');

// ---------------------------------------------------------------------------
section('change feed resets when the retained log is empty');

// The head is the id sequence's, which the trim does not rewind: a cursor
// short of it may have missed a trimmed change and is reset; a cursor at it
// missed nothing, so a client reset once parks there instead of being reset,
// and walking the index, on every poll of a quiet site.
$head = _drive_changes_head($dblink);
$dblink->beginTransaction();
try {
	$dblink->exec("DELETE FROM fch_file_changes");
	$rEmpty = drive_changes_logic(array('cursor' => max(1, $head - 1)));
	check(!empty($rEmpty->data['reset']), 'a cursor short of the head against an emptied change log returns reset:true');
	check((int)($rEmpty->data['next_cursor'] ?? -1) === $head, 'the reset hands back the head, which outlives the trimmed rows');
	$rHead = drive_changes_logic(array('cursor' => $head));
	check(empty($rHead->data['reset']), 'a cursor at the head of an emptied change log is up to date, not reset');
} finally {
	$dblink->rollBack();
}

// ---------------------------------------------------------------------------
section('version bytes bill the file owner, not the saver');

$usageA_v = DriveUsage::recompute($ownerA->key);
$usageB_v = DriveUsage::recompute($editorB->key);
$vtmp = tempnam(sys_get_temp_dir(), 'fixpack_v');
file_put_contents($vtmp, str_repeat('v', 2500));
$vblob = FileBlob::createFromPath($vtmp, 'application/octet-stream', true);
FileVersion::save_new_content($fInC, $vblob, $editorB->key); // saved BY the editor
// fInC's previous head becomes a version (still billed to A); the 2500-byte blob is the new head.
check(DriveUsage::recompute($ownerA->key) === $usageA_v + 2500, 'owner usage grows by the new head; demoted version still bills the owner');
check(DriveUsage::recompute($editorB->key) === $usageB_v, 'the saver\'s usage is unchanged');

// ---------------------------------------------------------------------------
section('trash purge destroys only Drive files');

$purge_owner = make_user('fixpurge');
$nonDrive = File::createFromBytes('nd-' . bin2hex(random_bytes(6)), 'avatar.bin', 'application/octet-stream', $purge_owner->key, array('fil_private' => true, 'fil_source' => File::SOURCE_ENTITY_PHOTO));
$made_files[] = $nonDrive->key;
$oldDrive = fixpack_file('od-' . bin2hex(random_bytes(6)), 'old-drive.bin', $purge_owner->key);
$newDrive = fixpack_file('nw-' . bin2hex(random_bytes(6)), 'new-drive.bin', $purge_owner->key);

$stale = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
$dblink->prepare("UPDATE fil_files SET fil_delete_time = ? WHERE fil_file_id IN (?, ?)")->execute(array($stale, (int)$nonDrive->key, (int)$oldDrive->key));
$dblink->prepare("UPDATE fil_files SET fil_delete_time = now() WHERE fil_file_id = ?")->execute(array((int)$newDrive->key));

File::purgeExpiredTrash(30);

$exists = function ($id) use ($dblink) {
	$q = $dblink->prepare("SELECT 1 FROM fil_files WHERE fil_file_id = ?");
	$q->execute(array((int)$id));
	return $q->fetchColumn() !== false;
};
check($exists($nonDrive->key), 'a soft-deleted NON-Drive file survives the Drive trash purge');
check(!$exists($oldDrive->key), 'an over-retention Drive trash file is purged');
check($exists($newDrive->key), 'a freshly trashed Drive file is kept');

// ---------------------------------------------------------------------------
section('share_sync reports unresolvable grantees');

$session->clear_api_user();
$session->set_api_user($ownerA->key);
$rSync = drive_share_sync_logic(array(
	'entity_type' => 'file',
	'entity_id'   => (int)$fInC->key,
	'grants'      => array(
		$viewerC->get('usr_email')       => 'viewer',
		'nobody-here@invalid.example'    => 'editor',
	),
));
check(($rSync->data['granted_count'] ?? -1) === 1, 'granted_count counts only applied grants');
check(($rSync->data['skipped'] ?? array()) === array('nobody-here@invalid.example'), 'unresolvable email is reported as skipped');

// ---------------------------------------------------------------------------
section('a number shares only with someone already on the list (S45)');

// The file is shared with viewerC now, by email. The dialog sends a listed
// person by number; any other number is skipped, with the same answer whether
// or not an account has it, and makes no share and no notice.
$session->clear_api_user();
$strangerS = make_user('fixstranger');
$closedU = make_user('fixclosed');
(new User($closedU->key, TRUE))->soft_delete();
$session->set_api_user($ownerA->key);
$nobody = (int)$dblink->query('SELECT COALESCE(MAX(usr_user_id), 0) + 100000 FROM usr_users')->fetchColumn();
$notices = function ($uid) use ($dblink) {
	$q = $dblink->prepare('SELECT COUNT(*) FROM ntf_notifications WHERE ntf_usr_user_id = ?');
	$q->execute(array((int)$uid));
	return (int)$q->fetchColumn();
};
$stranger_notices = $notices($strangerS->key);
$rNum = drive_share_sync_logic(array(
	'entity_type' => 'file',
	'entity_id'   => (int)$fInC->key,
	'grants'      => array(
		(string)$viewerC->key       => 'editor',
		(string)$strangerS->key     => 'viewer',
		(string)$nobody             => 'viewer',
		$closedU->get('usr_email')  => 'viewer',
	),
));
check(($rNum->data['granted_count'] ?? -1) === 1, 'only the person already on the list counts', json_encode($rNum->data));
check(($rNum->data['skipped'] ?? array()) === array((string)$strangerS->key, (string)$nobody, $closedU->get('usr_email')),
	'a stranger\'s number, a number nobody has and a closed account are skipped alike', json_encode($rNum->data['skipped'] ?? null));
check(FileAccessGrant::role_for('file', (int)$fInC->key, $viewerC->key) === 'editor', 'a listed person\'s number still changes their role');
check(FileAccessGrant::role_for('file', (int)$fInC->key, $strangerS->key) === null, 'the stranger holds no share');
check($notices($strangerS->key) === $stranger_notices, 'and is sent no notice');
$rMail = drive_share_sync_logic(array(
	'entity_type' => 'file',
	'entity_id'   => (int)$fInC->key,
	'grants'      => array((string)$viewerC->key => 'editor', $strangerS->get('usr_email') => 'viewer'),
));
check(($rMail->data['granted_count'] ?? -1) === 2 && FileAccessGrant::role_for('file', (int)$fInC->key, $strangerS->key) === 'viewer',
	'the same person added by email is shared with');

// ---------------------------------------------------------------------------
section('the dedup short-circuit obeys the sibling-name rule and creates in place');

// This path creates the File itself and never reaches upload_complete, so it
// needs the name rule of its own. Untested, it answered a taken name with a raw
// SQLSTATE[23505] the sync client could only withdraw the work over — 779 of
// them in one soak campaign. It also created at the root and moved the row
// afterwards, so an upload could collide with an unrelated root file.
$session->clear_api_user();
$session->set_api_user($ownerA->key);
$rDedupDir = drive_folder_create_logic(array('name' => 'FixDedup_' . bin2hex(random_bytes(3))));
$dedup_dir = (int)$rDedupDir->data['folder']['id']; $made_folders[] = $dedup_dir;

$twin = 'fixpack-twin-' . bin2hex(random_bytes(16));
$twin_sha = hash('sha256', $twin);
$held = fixpack_file($twin, 'twin.bin', $ownerA->key, $dedup_dir);
check((int)$held->get('fil_fol_folder_id') === $dedup_dir, 'the twin is held in the folder');

// A second file of the same name in the same folder is refused as the name
// clash it is, with the marker a client acts on.
$rTaken = drive_upload_init_logic(array(
	'name' => 'twin.bin', 'size_bytes' => strlen($twin), 'sha256' => $twin_sha, 'folder_id' => $dedup_dir,
));
check($rTaken->error !== null, 'a dedup init onto a taken name is refused');
check(($rTaken->data['reason'] ?? '') === 'name_taken',
	'and answers name_taken rather than a database fault: ' . substr((string)$rTaken->error, 0, 80));
if (!empty($rTaken->data['file']['id'])) { $made_files[] = (int)$rTaken->data['file']['id']; }

// A free name dedups, and lands in the folder it was asked for — never at the
// root on the way past.
$rFree = drive_upload_init_logic(array(
	'name' => 'twin-copy.bin', 'size_bytes' => strlen($twin), 'sha256' => $twin_sha, 'folder_id' => $dedup_dir,
));
check(($rFree->data['deduped'] ?? false) === true, 'a free name still dedups');
$free_id = (int)($rFree->data['file']['id'] ?? 0);
if ($free_id) { $made_files[] = $free_id; }
$free_file = new File($free_id, true);
check((int)$free_file->get('fil_fol_folder_id') === $dedup_dir,
	'the deduped file is created in its destination folder, not at the root');

// ---------------------------------------------------------------------------
section('nothing new may be placed into a trashed folder');

// Two devices race: one puts a folder in the trash while the other is still
// putting things into it. Whichever arrives second, the server must refuse —
// a live item under a trashed parent appears in no listing, so no client can
// ever be told where it belongs and it stays there costing quota forever.
$rDoomed = drive_folder_create_logic(array('name' => 'FixDoomed_' . bin2hex(random_bytes(3))));
$doomed = (int)$rDoomed->data['folder']['id']; $made_folders[] = $doomed;
$rBystander = drive_folder_create_logic(array('name' => 'FixBystander_' . bin2hex(random_bytes(3))));
$bystander = (int)$rBystander->data['folder']['id']; $made_folders[] = $bystander;
$mover = fixpack_file('mover-' . bin2hex(random_bytes(6)), 'mover.bin', $ownerA->key, $bystander);

drive_trash_logic(array('entity_type' => 'folder', 'entity_id' => $doomed));

$rSub = drive_folder_create_logic(array('name' => 'TooLate', 'parent_id' => $doomed));
check($rSub->error !== null, 'a subfolder cannot be created in a trashed folder');
check(($rSub->data['reason'] ?? '') === 'parent_trashed',
	'and the refusal is marked parent_trashed, so a sync client can act on it');

$late = 'late-' . bin2hex(random_bytes(6));
$rLate = drive_upload_init_logic(array(
	'name' => 'late.bin', 'size_bytes' => strlen($late),
	'sha256' => hash('sha256', $late), 'folder_id' => $doomed,
));
check($rLate->error !== null, 'an upload cannot be started into a trashed folder');
check(($rLate->data['reason'] ?? '') === 'parent_trashed', 'the upload refusal is marked too');
if (!empty($rLate->data['file']['id'])) { $made_files[] = (int)$rLate->data['file']['id']; }

$rMoveIn = drive_move_logic(array(
	'entity_type' => 'file', 'entity_id' => (int)$mover->key, 'parent_id' => $doomed,
));
check($rMoveIn->error !== null, 'an item cannot be moved into a trashed folder');
check(($rMoveIn->data['reason'] ?? '') === 'parent_trashed', 'the move refusal is marked too');
$mover->load();
check((int)$mover->get('fil_fol_folder_id') === $bystander,
	'and the refused move left the item where it was');

// The whole point, stated as the invariant rather than as three refusals:
// nothing live is sitting under the trashed folder.
$orphans = (int)$dblink->query(
	"SELECT (SELECT COUNT(*) FROM fil_files WHERE fil_fol_folder_id = $doomed AND fil_delete_time IS NULL)
	      + (SELECT COUNT(*) FROM fol_folders WHERE fol_parent_folder_id = $doomed AND fol_delete_time IS NULL)"
)->fetchColumn();
check($orphans === 0, 'no live item is left hidden under the trashed folder');

harness_finish();
