<?php
/** @joinery-test
 * name: drive_sync_contract
 * tier: db
 * env: dev-only
 * needs: []
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/LogicResult.php'));
require_once(PathHelper::getIncludePath('includes/DriveHelper.php'));
require_once(PathHelper::getIncludePath('data/users_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));
require_once(PathHelper::getIncludePath('data/folders_class.php'));
require_once(PathHelper::getIncludePath('data/file_changes_class.php'));
require_once(PathHelper::getIncludePath('data/api_keys_class.php'));
require_once(PathHelper::getIncludePath('data/sync_devices_class.php'));
require_once(PathHelper::getIncludePath('data/device_links_class.php'));
require_once(PathHelper::getIncludePath('logic/drive_folder_create_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_share_sync_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_trash_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_changes_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_stat_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_index_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_rename_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_move_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_upload_init_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_upload_complete_logic.php'));
require_once(PathHelper::getIncludePath('logic/vault_client_probe_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_devices_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_device_rename_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_device_revoke_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_device_link_info_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_device_link_deny_logic.php'));
require_once(PathHelper::getIncludePath('logic/drive_device_link_approve_logic.php'));
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));

$made_files = array(); $made_folders = array(); $made_links = array(); $made_devices = array();
harness_defer(function () use (&$made_files, &$made_folders, &$made_links, &$made_devices) {
	$dblink = DbConnector::get_instance()->get_db_link();
	foreach ($made_files as $fid) { $f = new File((int)$fid, true); if ($f->key) { $f->permanent_delete(); } }
	foreach (array_reverse($made_folders) as $fid) {
		$dblink->prepare("DELETE FROM fga_file_access_grants WHERE fga_entity_type='folder' AND fga_entity_id=?")->execute(array((int)$fid));
		$dblink->prepare("DELETE FROM fol_folders WHERE fol_folder_id=?")->execute(array((int)$fid));
	}
	foreach ($made_devices as $did) { $dblink->prepare("DELETE FROM sde_sync_devices WHERE sde_sync_device_id=?")->execute(array((int)$did)); }
	foreach ($made_links as $lid) { $dblink->prepare("DELETE FROM dlk_device_links WHERE dlk_device_link_id=?")->execute(array((int)$lid)); }
});

harness_set_setting_mem('drive_active', '1');

$owner   = make_user('synccontractowner');
$grantee = make_user('synccontractgrantee');

$session = SessionControl::get_instance();
$session->set_api_user($owner->key);
harness_defer(function () use ($session) { $session->clear_api_user(); });

$tag = bin2hex(random_bytes(3));

// ---------------------------------------------------------------------------
section('file_export carries the sync identity fields');

$rF = drive_folder_create_logic(array('name' => 'SyncF_' . $tag));
$F = (int)$rF->data['folder']['id']; $made_folders[] = $F;

$body = 'sync-' . bin2hex(random_bytes(8));
$X = File::createFromBytes($body, 'x.txt', 'text/plain', $owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$X->set('fil_fol_folder_id', $F);
$X->set('fil_content_modified_time', '2021-03-04 05:06:07');
$X->save();
$made_files[] = $X->key;
$created_change = FileChange::record(FileChange::KIND_CREATED, 'file', $X->key, $owner->key, $owner->key);

DriveHelper::forget_sync_meta($X->key);
$export = DriveHelper::file_export(new File($X->key, true));

check(array_key_exists('content_sha256', $export), 'file_export declares content_sha256');
check($export['content_sha256'] === hash('sha256', $body), 'content_sha256 is the head blob hash',
	var_export($export['content_sha256'], true));
check(strpos((string)$export['modified_time'], '2021-03-04 05:06:07') === 0,
	'modified_time round-trips the client mtime', var_export($export['modified_time'], true));
check((int)$export['head_change_id'] === (int)$created_change->key,
	'head_change_id points at the change that established the content',
	'got ' . var_export($export['head_change_id'], true) . ' want ' . $created_change->key);

$content_change = FileChange::record(FileChange::KIND_CONTENT, 'file', $X->key, $owner->key, $owner->key);
DriveHelper::forget_sync_meta($X->key);
$export2 = DriveHelper::file_export(new File($X->key, true));
check((int)$export2['head_change_id'] === (int)$content_change->key,
	'head_change_id advances with a new content change');

// A file that predates the feed has no proof, and says so rather than guessing.
$Y = File::createFromBytes('nofeed-' . $tag, 'y.txt', 'text/plain', $owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$Y->set('fil_fol_folder_id', $F); $Y->save();
$made_files[] = $Y->key;
DriveHelper::forget_sync_meta($Y->key);
$exportY = DriveHelper::file_export(new File($Y->key, true));
check((int)$exportY['head_change_id'] === 0, 'a file with no feed rows reports head_change_id 0');
check($exportY['modified_time'] === null || $exportY['modified_time'] === '',
	'a file with no client mtime reports none');

// ---------------------------------------------------------------------------
section('drive_stat: batch fetch, missing marking, URL suppression');

$stat = drive_stat_logic(array('entities' => array(
	array('entity_type' => 'file',   'entity_id' => (int)$X->key),
	array('entity_type' => 'folder', 'entity_id' => $F),
	array('entity_type' => 'file',   'entity_id' => 999888777),
)));
check(!$stat->error, 'drive_stat succeeds', (string)$stat->error);
check(count($stat->data['items']) === 2, 'drive_stat returns the visible entities');
check(count($stat->data['missing']) === 1, 'drive_stat reports the unknown entity as missing');
check($stat->data['missing'][0]['entity_id'] === 999888777, 'the missing entry names the entity asked for');

$stat_file = null;
foreach ($stat->data['items'] as $item) { if ($item['entity_type'] === 'file') { $stat_file = $item; } }
check($stat_file !== null && $stat_file['download_url'] === null,
	'drive_stat withholds signed URLs by default');

$stat_urls = drive_stat_logic(array(
	'entities' => array(array('entity_type' => 'file', 'entity_id' => (int)$X->key)),
	'urls' => true,
));
check(!empty($stat_urls->data['items'][0]['download_url']), 'urls:true mints the download URL');

// Duplicate requests collapse rather than multiplying the answer.
$stat_dupe = drive_stat_logic(array('entities' => array(
	array('entity_type' => 'file', 'entity_id' => (int)$X->key),
	array('entity_type' => 'file', 'entity_id' => (int)$X->key),
)));
check(count($stat_dupe->data['items']) === 1, 'a repeated entity is answered once');

// A file the caller cannot see is missing, not an error and not a leak.
$session->set_api_user($grantee->key);
$stat_other = drive_stat_logic(array('entities' => array(
	array('entity_type' => 'file', 'entity_id' => (int)$X->key),
)));
check(count($stat_other->data['items']) === 0 && count($stat_other->data['missing']) === 1,
	'an entity the caller cannot read is reported missing');
$session->set_api_user($owner->key);

$too_many = array();
for ($i = 0; $i < DRIVE_STAT_MAX + 1; $i++) { $too_many[] = array('entity_type' => 'file', 'entity_id' => $i + 1); }
check(drive_stat_logic(array('entities' => $too_many))->error !== null,
	'drive_stat refuses a batch over its cap');

// ---------------------------------------------------------------------------
section('drive_index: keyset walk, trash inclusion, shared scope');

$trashed = File::createFromBytes('trash-' . $tag, 'z.txt', 'text/plain', $owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$trashed->set('fil_fol_folder_id', $F); $trashed->save();
$made_files[] = $trashed->key;
drive_trash_logic(array('entity_type' => 'file', 'entity_id' => $trashed->key));

$seen_ids = array('folder' => array(), 'file' => array());
$cursor = null;
$pages = 0;
do {
	$page = drive_index_logic(array('after_id' => $cursor, 'limit' => 2));
	check(!$page->error, 'drive_index page succeeds', (string)$page->error);
	foreach ($page->data['items'] as $item) {
		$seen_ids[$item['entity_type']][] = (int)$item['id'];
	}
	$cursor = $page->data['next_after_id'];
	$pages++;
} while (empty($page->data['done']) && $pages < 50);

check($pages < 50, 'the walk terminates');
check(in_array($F, $seen_ids['folder'], true), 'the walk includes the owner\'s folder');
check(in_array((int)$X->key, $seen_ids['file'], true), 'the walk includes the owner\'s file');
check(in_array((int)$trashed->key, $seen_ids['file'], true), 'the walk includes trashed files');
check(count($seen_ids['file']) === count(array_unique($seen_ids['file'])),
	'paging never returns the same file twice');

$folder_page = drive_index_logic(array('limit' => 2000));
$trashed_row = null;
foreach ($folder_page->data['items'] as $item) {
	if ($item['entity_type'] === 'file' && (int)$item['id'] === (int)$trashed->key) { $trashed_row = $item; }
}
check($trashed_row !== null && $trashed_row['deleted'] === true, 'a trashed file is marked deleted, not omitted');
check($trashed_row !== null && $trashed_row['download_url'] === null, 'drive_index withholds signed URLs');

// Shared scope: what the grantee reaches, annotated with the granting root.
drive_share_sync_logic(array('entity_type' => 'folder', 'entity_id' => $F,
	'grants' => array($grantee->get('usr_email') => 'viewer')));

$session->set_api_user($grantee->key);
$shared = drive_index_logic(array('scope' => 'shared', 'limit' => 2000));
check(!$shared->error, 'drive_index shared scope succeeds', (string)$shared->error);
$shared_folder = null; $shared_file = null;
foreach ($shared->data['items'] as $item) {
	if ($item['entity_type'] === 'folder' && (int)$item['id'] === $F) { $shared_folder = $item; }
	if ($item['entity_type'] === 'file' && (int)$item['id'] === (int)$X->key) { $shared_file = $item; }
}
check($shared_folder !== null, 'the shared scope returns the granted folder');
check($shared_file !== null, 'the shared scope reaches files inside the granted folder');
check($shared_folder !== null && isset($shared_folder['grant_root'])
	&& (int)$shared_folder['grant_root']['id'] === $F,
	'shared items name the granting root');

$mine_for_grantee = drive_index_logic(array('scope' => 'mine', 'limit' => 2000));
$leaked = false;
foreach ($mine_for_grantee->data['items'] as $item) {
	if ($item['entity_type'] === 'file' && (int)$item['id'] === (int)$X->key) { $leaked = true; }
}
check(!$leaked, 'the mine scope does not include another user\'s files');
$session->set_api_user($owner->key);

check(drive_index_logic(array('after_id' => 'garbage'))->error !== null,
	'an unparseable cursor is refused rather than silently restarting the walk');

// ---------------------------------------------------------------------------
section('vault_client_probe is lean');

$vault = vault_client_probe_logic(array('scope' => 'drive'));
check(!$vault->error, 'vault_client_probe succeeds', (string)$vault->error);
check(array_key_exists('set_up', $vault->data)
	&& array_key_exists('public_key', $vault->data)
	&& array_key_exists('key_generation', $vault->data),
	'vault_client_probe answers the three facts');
foreach (array('wrappings', 'salt', 'kdf_params', 'prf_context') as $forbidden) {
	check(!array_key_exists($forbidden, $vault->data),
		"vault_client_probe withholds $forbidden");
}
check(vault_client_probe_logic(array())->data['scope'] === 'drive',
	'with no scope named it answers for the drive vault, as the sync client asks');
if (VaultScopes::isClientCustody('passwords')) {
	$pw = vault_client_probe_logic(array('scope' => 'passwords'));
	check(!$pw->error && array_key_exists('key_generation', $pw->data),
		'it answers for any registered client-custody scope');
}
check(vault_client_probe_logic(array('scope' => 'user'))->error !== null,
	'it refuses the server-custody scope: that key is never a native client\'s');
check(vault_client_probe_logic(array('scope' => 'no_such_scope'))->error !== null,
	'it refuses a scope nothing registers');

// ---------------------------------------------------------------------------
section('device link ceremony state machine');

$code = DeviceLink::generate_code();
check(strlen($code) === 8, 'a link code is eight characters');
check(DeviceLink::normalize_code('abcd-efgh') === 'ABCDEFGH', 'codes normalize case and separators');
check(DeviceLink::normalize_code('O1IL') === '0111', 'lookalike characters fold to what the user meant');
check(DeviceLink::hash_code('abcd-efgh') === DeviceLink::hash_code('ABCDEFGH'),
	'a code hashes the same however it was typed');

$poll_token = bin2hex(random_bytes(32));
$link = new DeviceLink(NULL);
$link->set('dlk_code_hash', DeviceLink::hash_code($code));
$link->set('dlk_poll_token_hash', DeviceLink::hash_token($poll_token));
$link->set('dlk_device_name', 'Test Workstation');
$link->set('dlk_platform', SyncDevice::PLATFORM_WINDOWS);
$link->set('dlk_device_pubkey', base64_encode(random_bytes(32)));
$link->set('dlk_request_ip', '198.51.100.7');
$link->set('dlk_status', DeviceLink::STATUS_PENDING);
$link->set('dlk_expires_time', gmdate('Y-m-d H:i:s', time() + DeviceLink::TTL_SECONDS));
$link->save();
$made_links[] = $link->key;

$found = DeviceLink::load_open_by_code(strtolower($code));
check($found && (int)$found->key === (int)$link->key, 'an open ceremony loads by its code');
check(DeviceLink::load_by_poll_token($poll_token) !== null, 'a ceremony loads by its poll token');
check(DeviceLink::load_open_by_code('ZZZZZZZZ') === null, 'an unknown code finds nothing');

$info = drive_device_link_info_logic(array('code' => $code));
check(!$info->error, 'the approval page can read the pending ceremony', (string)$info->error);
check($info->data['device_name'] === 'Test Workstation', 'the ceremony reports the device name');
check($info->data['request_ip'] === '198.51.100.7', 'the ceremony reports where the request came from');
check($info->data['supports_vault'] === true, 'a device with a public key can receive the vault key');

// A device that offers a key gets a code made from that key, and the page is
// handed what it needs to work the code out again (assets/js/device-link.js).
$vector_key = base64_encode(str_repeat("\x07", XWing::PUBLIC_KEY_BYTES));
check(DeviceLink::code_for_key($vector_key, base64_encode(str_repeat("\x09", 16))) === 'H8ME3V53',
	'a key and nonce give the known code (the vector tests/vault/device_link_code.mjs holds too)');
$keyed_pub = base64_encode(random_bytes(XWing::PUBLIC_KEY_BYTES));
list($keyed_code, $keyed_nonce) = DeviceLink::issue_code($keyed_pub);
list($again_code, $again_nonce) = DeviceLink::issue_code($keyed_pub);
check(strlen($keyed_code) === 8 && $keyed_code === DeviceLink::normalize_code($keyed_code)
	&& $keyed_code === DeviceLink::code_for_key($keyed_pub, (string)$keyed_nonce), 'an issued code is the one its key and nonce give');
check($again_nonce !== $keyed_nonce && $again_code !== $keyed_code, 'the same key gets a new code each time');
check(DeviceLink::code_for_key(base64_encode(random_bytes(XWing::PUBLIC_KEY_BYTES)), (string)$keyed_nonce) !== $keyed_code,
	'another key under the same nonce does not give that code');
$plain_issue = DeviceLink::issue_code('');
check(strlen($plain_issue[0]) === 8 && $plain_issue[1] === null, 'a device with no key gets a random code and no nonce');
$keyed = new DeviceLink(NULL);
$keyed->set('dlk_code_hash', DeviceLink::hash_code($keyed_code));
$keyed->set('dlk_poll_token_hash', DeviceLink::hash_token(bin2hex(random_bytes(32))));
$keyed->set('dlk_device_name', 'Keyed Workstation');
$keyed->set('dlk_platform', SyncDevice::PLATFORM_WINDOWS);
$keyed->set('dlk_device_pubkey', $keyed_pub);
$keyed->set('dlk_code_nonce', $keyed_nonce);
$keyed->set('dlk_status', DeviceLink::STATUS_PENDING);
$keyed->set('dlk_expires_time', gmdate('Y-m-d H:i:s', time() + DeviceLink::TTL_SECONDS));
$keyed->save();
$made_links[] = $keyed->key;
$keyed_info = drive_device_link_info_logic(array('code' => $keyed_code));
check(!$keyed_info->error && $keyed_info->data['code_nonce'] === $keyed_nonce && $keyed_info->data['device_pubkey'] === $keyed_pub,
	'the approval page is handed the key and the nonce its code was made from', (string)$keyed_info->error);

// The one-time secret survives exactly one collection.
$link->seal_secret('super-secret-plaintext');
$link->save();
$reloaded = new DeviceLink((int)$link->key, true);
check($reloaded->get('dlk_secret_once') !== 'super-secret-plaintext',
	'the minted secret is not stored in the clear');
check($reloaded->open_secret() === 'super-secret-plaintext', 'the minted secret round-trips');
$reloaded->scrub_secrets();
$after_scrub = new DeviceLink((int)$link->key, true);
check($after_scrub->open_secret() === null, 'scrubbing removes the secret');
check($after_scrub->get('dlk_sealed_vault_key') === null, 'scrubbing removes the sealed vault key');
check($after_scrub->get('dlk_sealed_vault_keys') === null, 'and every other vault\'s sealed key');

// Expiry closes the door without any sweep having to run.
$link->set('dlk_expires_time', gmdate('Y-m-d H:i:s', time() - 60));
$link->save();
check(DeviceLink::load_open_by_code($code) === null, 'an expired ceremony no longer opens');
check((new DeviceLink((int)$link->key, true))->is_expired(), 'an expired ceremony knows it');

// Denial ends it early.
$link->set('dlk_expires_time', gmdate('Y-m-d H:i:s', time() + DeviceLink::TTL_SECONDS));
$link->set('dlk_status', DeviceLink::STATUS_PENDING);
$link->save();
$deny = drive_device_link_deny_logic(array('code' => $code));
check(!$deny->error && !empty($deny->data['denied']), 'a ceremony can be refused', (string)$deny->error);
check(DeviceLink::load_open_by_code($code) === null, 'a refused ceremony is closed');

// ---------------------------------------------------------------------------
section('device link hands over each chosen vault');

// Approval names the vaults a device receives: Drive's in sealed_vault_key,
// the rest in sealed_vault_keys. The owner holds no second factor, so the
// step-up has nothing to ask for (the approve logic's own rule).
vault_fixture_client_vault((int)$owner->key, base64_encode(random_bytes(32)), 'drive');
$other_scope = null;
foreach (VaultScopes::contentScopes() as $cs) {
	if ($cs !== 'drive') { $other_scope = $cs; break; }
}
if ($other_scope !== null) {
	vault_fixture_client_vault((int)$owner->key, base64_encode(random_bytes(32)), $other_scope);
}

$open_link = function () use (&$made_links) {
	$c = DeviceLink::generate_code();
	$l = new DeviceLink(NULL);
	$l->set('dlk_code_hash', DeviceLink::hash_code($c));
	$l->set('dlk_poll_token_hash', DeviceLink::hash_token(bin2hex(random_bytes(32))));
	$l->set('dlk_device_name', 'Vault Workstation');
	$l->set('dlk_platform', SyncDevice::PLATFORM_LINUX);
	$l->set('dlk_device_pubkey', base64_encode(random_bytes(32)));
	$l->set('dlk_request_ip', '198.51.100.8');
	$l->set('dlk_status', DeviceLink::STATUS_PENDING);
	$l->set('dlk_expires_time', gmdate('Y-m-d H:i:s', time() + DeviceLink::TTL_SECONDS));
	$l->save();
	$made_links[] = $l->key;
	return array($c, $l);
};
$register_minted = function ($result) {
	if (!$result->error && !empty($result->data['device_id'])) {
		$dev = new SyncDevice((int)$result->data['device_id'], true);
		harness_register_row('sde_sync_devices', 'sde_sync_device_id', (int)$dev->key);
		harness_register_row('apk_api_keys', 'apk_api_key_id', (int)$dev->get('sde_apk_api_key_id'));
	}
};

list($c1, $l1) = $open_link();
check(drive_device_link_approve_logic(array('code' => $c1, 'sealed_vault_keys' => array('drive' => 'x')))->error !== null,
	'Drive\'s key is refused in sealed_vault_keys: it has its own field, the one the sync client reads');
check(drive_device_link_approve_logic(array('code' => $c1, 'sealed_vault_keys' => array('no_such_scope' => 'x')))->error !== null,
	'an unregistered vault is refused');
check(drive_device_link_approve_logic(array('code' => $c1, 'sealed_vault_keys' => array('user' => 'x')))->error !== null,
	'the server-custody vault is refused: its key is never a device\'s');
check(DeviceLink::load_open_by_code($c1) !== null, 'and no refusal closed the ceremony');

if ($other_scope !== null) {
	$session->set_api_user($grantee->key);
	list($cg, $lg) = $open_link();
	check(drive_device_link_approve_logic(array('code' => $cg, 'sealed_vault_keys' => array($other_scope => 'x')))->error !== null,
		'a vault the user has not set up is refused');
	$session->set_api_user($owner->key);

	// A link the computer opened itself is the Drive app, which opens Drive's
	// key and no other (DeviceLink::vault_scopes_it_takes).
	$db = DbConnector::get_instance()->get_db_link();
	$keys_before = (int)$db->query('SELECT COUNT(*) FROM apk_api_keys WHERE apk_usr_user_id = ' . (int)$owner->key)->fetchColumn();
	$both = drive_device_link_approve_logic(array(
		'code' => $c1,
		'enable_vault' => true,
		'sealed_vault_key' => 'drive-sealed-blob',
		'sealed_vault_keys' => array($other_scope => 'other-sealed-blob'),
	));
	$register_minted($both);
	check($both->error !== null
		&& (int)$db->query('SELECT COUNT(*) FROM apk_api_keys WHERE apk_usr_user_id = ' . (int)$owner->key)->fetchColumn() === $keys_before,
		'a computer is not handed a second vault beside Drive\'s, and nothing is minted', (string)$both->error);
	check(DeviceLink::load_open_by_code($c1) !== null, 'and the refusal left the ceremony open');

	$approved = drive_device_link_approve_logic(array(
		'code' => $c1,
		'enable_vault' => true,
		'sealed_vault_key' => 'drive-sealed-blob',
	));
	$register_minted($approved);
	check(!$approved->error && ($approved->data['vault_scopes'] ?? null) === array('drive'),
		'it receives Drive\'s key alone', (string)$approved->error);
	$l1r = new DeviceLink((int)$l1->key, true);
	check($l1r->get('dlk_sealed_vault_key') === 'drive-sealed-blob', 'Drive\'s key is stored where the sync client collects it');
	check(in_array($l1r->get('dlk_sealed_vault_keys'), array(null, ''), true), 'and no other vault\'s key is stored');
	$dev = new SyncDevice((int)$approved->data['device_id'], true);
	check($dev->vault_scopes() === array('drive'), 'the device records the one vault it holds');
	check(($dev->export()['vault_scopes'] ?? null) === array('drive'), 'and says so in its export');

	// A link an app already signed in opened (device_key_enroll) can take any
	// content vault: both keys are stored, the other one by scope.
	$app = ApiKey::CreateSessionKey($owner->key, 'Vault Phone');
	harness_register_row('apk_api_keys', 'apk_api_key_id', (int)$app['api_key']->key);
	list($cb, $lb) = $open_link();
	$lb->set('dlk_bound', true);
	$lb->set('dlk_usr_user_id', (int)$owner->key);
	$lb->set('dlk_apk_api_key_id', (int)$app['api_key']->key);
	$lb->set('dlk_platform', SyncDevice::PLATFORM_IOS);
	$lb->save();
	$bound = drive_device_link_approve_logic(array(
		'code' => $cb,
		'enable_vault' => true,
		'sealed_vault_key' => 'drive-sealed-blob-2',
		'sealed_vault_keys' => array($other_scope => 'other-sealed-blob'),
	));
	if (!$bound->error && !empty($bound->data['device_id'])) {
		harness_register_row('sde_sync_devices', 'sde_sync_device_id', (int)$bound->data['device_id']);
	}
	check(!$bound->error && ($bound->data['vault_scopes'] ?? null) === array('drive', $other_scope),
		'a signed-in app receives Drive and another vault in one approval', (string)$bound->error);
	$lbr = new DeviceLink((int)$lb->key, true);
	check($lbr->get('dlk_sealed_vault_key') === 'drive-sealed-blob-2', 'Drive\'s key is stored in its own field');
	check(json_decode((string)$lbr->get('dlk_sealed_vault_keys'), true) === array($other_scope => 'other-sealed-blob'),
		'the other vault\'s key is stored by scope');
	$bdev = new SyncDevice((int)$bound->data['device_id'], true);
	check($bdev->vault_scopes() === array('drive', $other_scope), 'the app\'s device records both vaults');
} else {
	harness_skip('multi-vault handoff', 'no client-custody scope beyond drive is registered here');
}

list($c2, $l2) = $open_link();
$plain = drive_device_link_approve_logic(array('code' => $c2));
$register_minted($plain);
check(!$plain->error && ($plain->data['vault_scopes'] ?? null) === array(), 'a device given no vault holds none');
check((new SyncDevice((int)$plain->data['device_id'], true))->vault_scopes() === array(), 'and records none');

// ---------------------------------------------------------------------------
section('sync devices: listing, rename, revoke, check-in');

$minted = ApiKey::CreateSessionKey($owner->key, 'Test Workstation');
harness_register_key_id($minted['api_key']->key);

$device = new SyncDevice(NULL);
$device->set('sde_usr_user_id', $owner->key);
$device->set('sde_apk_api_key_id', (int)$minted['api_key']->key);
$device->set('sde_device_name', 'Test Workstation');
$device->set('sde_platform', SyncDevice::PLATFORM_WINDOWS);
$device->save();
$made_devices[] = $device->key;

$listed = drive_devices_logic(array());
$found_device = null;
foreach ($listed->data['devices'] as $d) { if ((int)$d['id'] === (int)$device->key) { $found_device = $d; } }
check($found_device !== null, 'a linked device appears in the caller\'s device list');
check($found_device !== null && $found_device['has_vault_key'] === false,
	'a device with no public key is shown as not holding the vault key');

check(SyncDevice::for_api_key($minted['api_key']->key) !== null,
	'a device resolves from the credential it authenticates with');

// The change feed doubles as the check-in.
$dblink = DbConnector::get_instance()->get_db_link();
$live_cursor = (int)$dblink->query("SELECT COALESCE(MAX(fch_file_change_id), 0) FROM fch_file_changes")->fetchColumn();
$before = $device->get('sde_last_seen_time');
$session->set_api_user($owner->key, (int)$minted['api_key']->key);
drive_changes_logic(array('cursor' => $live_cursor));
$stamped = new SyncDevice((int)$device->key, true);
check($before === null && $stamped->get('sde_last_seen_time') !== null,
	'polling the change feed records the device check-in');
check((int)$stamped->get('sde_last_cursor') === $live_cursor, 'the acknowledged cursor is recorded',
	'got ' . var_export($stamped->get('sde_last_cursor'), true) . ' want ' . $live_cursor);

// A device too far behind to replay incrementally is still a device that
// checked in — the reset answer must not read as "this machine went silent".
$dblink->prepare("UPDATE sde_sync_devices SET sde_last_seen_time = NULL WHERE sde_sync_device_id = ?")
	->execute(array((int)$device->key));
$reset = drive_changes_logic(array('cursor' => 1));
check(!empty($reset->data['reset']), 'a cursor before the retained window still resets');
check((new SyncDevice((int)$device->key, true))->get('sde_last_seen_time') !== null,
	'a device that has to re-list still records its check-in');

// The recorded position only ever moves forward, so a late or replayed request
// cannot rewind what the owner sees.
check((int)(new SyncDevice((int)$device->key, true))->get('sde_last_cursor') === $live_cursor,
	'a backwards cursor does not rewind the recorded position');

// The version the program says it runs is kept, so the site can tell which of
// its computers still run a release older than a change it depends on. The
// device checked in a moment ago and its cursor stands still: the version
// alone has to be reason enough to write.
check((new SyncDevice((int)$device->key, true))->get('sde_client_version') === null,
	'a device that never named a version holds none');
$_SERVER['HTTP_CLIENT_VERSION'] = '0.1.1';
drive_changes_logic(array('cursor' => $live_cursor));
$held_version = (new SyncDevice((int)$device->key, true))->get('sde_client_version');
check($held_version === '0.1.1', 'a check-in records the client-version the device sends',
	'got ' . var_export($held_version, true));
$_SERVER['HTTP_CLIENT_VERSION'] = '0.1.2';
drive_changes_logic(array('cursor' => $live_cursor));
$held_version = (new SyncDevice((int)$device->key, true))->get('sde_client_version');
check($held_version === '0.1.2', 'a program that updated itself says so within the hour',
	'got ' . var_export($held_version, true));
unset($_SERVER['HTTP_CLIENT_VERSION']);
$dblink->prepare("UPDATE sde_sync_devices SET sde_last_seen_time = NULL WHERE sde_sync_device_id = ?")
	->execute(array((int)$device->key));
drive_changes_logic(array('cursor' => $live_cursor));
$held = new SyncDevice((int)$device->key, true);
check($held->get('sde_last_seen_time') !== null && $held->get('sde_client_version') === '0.1.2',
	'a check-in that names no version keeps the one recorded',
	'got ' . var_export($held->get('sde_client_version'), true));
$_SERVER['HTTP_CLIENT_VERSION'] = "0.1.3\x00<b>";
drive_changes_logic(array('cursor' => $live_cursor));
check((new SyncDevice((int)$device->key, true))->get('sde_client_version') === '0.1.2',
	'a header that is no version is not stored');
unset($_SERVER['HTTP_CLIENT_VERSION']);
$session->set_api_user($owner->key);

$renamed = drive_device_rename_logic(array('device_id' => (int)$device->key, 'name' => 'Studio PC'));
check(!$renamed->error && $renamed->data['device']['device_name'] === 'Studio PC',
	'a device can be renamed', (string)$renamed->error);

// Another user cannot touch it.
$session->set_api_user($grantee->key);
check(drive_device_rename_logic(array('device_id' => (int)$device->key, 'name' => 'Stolen'))->error !== null,
	'another user cannot rename a device that is not theirs');
check(drive_device_revoke_logic(array('device_id' => (int)$device->key))->error !== null,
	'another user cannot revoke a device that is not theirs');
$session->set_api_user($owner->key);

$revoked = drive_device_revoke_logic(array('device_id' => (int)$device->key));
check(!$revoked->error && !empty($revoked->data['revoked']), 'a device can be unlinked', (string)$revoked->error);
$dead_key = new ApiKey((int)$minted['api_key']->key, true);
check($dead_key->get('apk_delete_time') !== null,
	'unlinking a device also revokes the credential it was using');
check((new SyncDevice((int)$device->key, true))->get('sde_delete_time') !== null,
	'the device row is retired');
$after_revoke = drive_devices_logic(array());
$still_there = false;
foreach ($after_revoke->data['devices'] as $d) { if ((int)$d['id'] === (int)$device->key) { $still_there = true; } }
check(!$still_there, 'a revoked device leaves the list');

// ---------------------------------------------------------------------------
section('a name refusal names its holder, in the shape a sync client reads');

// A client holding the same bytes as the file that holds a name knows the name
// is held by its own upload -- an upload that landed while its answer was lost
// -- and adopts that file rather than sending a second copy. It reads the
// holder from the refusal (docs/drive.md, Refusal reasons). The example in
// sync/jd-proto/tests/fixtures/name_taken_refusal.json is the shape: the
// client's parser and jd-sim's server are tested against the same file, so
// the three cannot drift apart again. They did: only the simulator named the
// holder, and the adoption ran nowhere else.
$example = json_decode((string)file_get_contents(
	dirname(PathHelper::getBasePath()) . '/sync/jd-proto/tests/fixtures/name_taken_refusal.json'), true);
check(is_array($example) && isset($example['file'], $example['folder']), 'the shared example is read');

/** Each key of a refusal's data with its JSON type, as the client receives it. */
function sc_shape($data) {
	$shape = array();
	foreach (json_decode(json_encode($data), true) as $k => $v) {
		$shape[$k] = gettype($v);
	}
	ksort($shape);
	return $shape;
}

function sc_names_holder($what, $r, $kind, $id, $name, $sha = null) {
	global $example;
	check($r instanceof LogicResult && $r->error !== null, "$what is refused");
	$data = $r instanceof LogicResult ? $r->data : array();
	check(sc_shape($data) === sc_shape($example[$kind]), "$what: the refusal has the example's keys and types",
		json_encode(sc_shape($data)));
	check(($data['holder_type'] ?? null) === $kind && ($data['holder_id'] ?? null) === (int)$id
		&& ($data['holder_name'] ?? null) === $name, "$what: it names the $kind holding the name",
		json_encode($data));
	if ($sha !== null) {
		check(($data['holder_sha256'] ?? null) === $sha, "$what: with the hash of the bytes the server holds");
	}
}

$rHome = drive_folder_create_logic(array('name' => 'Holders_' . $tag));
$home = (int)$rHome->data['folder']['id']; $made_folders[] = $home;

// Folders: create, rename and move onto a taken name.
$rTaken = drive_folder_create_logic(array('name' => 'Taken', 'parent_id' => $home));
$taken_id = (int)$rTaken->data['folder']['id']; $made_folders[] = $taken_id;
sc_names_holder('a second folder of that name', drive_folder_create_logic(array('name' => 'Taken', 'parent_id' => $home)),
	'folder', $taken_id, 'Taken');
$rOther = drive_folder_create_logic(array('name' => 'Other', 'parent_id' => $home));
$other_id = (int)$rOther->data['folder']['id']; $made_folders[] = $other_id;
sc_names_holder('a folder renamed onto it', drive_rename_logic(array(
	'entity_type' => 'folder', 'entity_id' => $other_id, 'name' => 'Taken')), 'folder', $taken_id, 'Taken');
$rStray = drive_folder_create_logic(array('name' => 'Taken'));
$stray_id = (int)$rStray->data['folder']['id']; $made_folders[] = $stray_id;
sc_names_holder('a folder moved onto it', drive_move_logic(array(
	'entity_type' => 'folder', 'entity_id' => $stray_id, 'parent_id' => $home)), 'folder', $taken_id, 'Taken');

// Files: an upload's start and its completion, a rename and a move.
$held_bytes = 'held-' . bin2hex(random_bytes(8));
$held_sha = hash('sha256', $held_bytes);
$held = File::createFromBytes($held_bytes, 'notes.txt~', 'text/plain', $owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE, 'fil_fol_folder_id' => $home));
$made_files[] = $held->key;
sc_names_holder('an upload to the name', drive_upload_init_logic(array(
	'name' => 'notes.txt~', 'size_bytes' => strlen($held_bytes), 'sha256' => $held_sha, 'folder_id' => $home)),
	'file', $held->key, 'notes.txt~', $held_sha);

// Two uploads start while the name is free; the second to finish is refused
// at completion, naming the first. This is the server's side of an upload that
// landed while its answer was lost and was then sent again.
$twice = 'twice-' . bin2hex(random_bytes(8));
$starts = array();
foreach (array(1, 2) as $n) {
	$r = drive_upload_init_logic(array('name' => 'twice.txt', 'size_bytes' => strlen($twice),
		'sha256' => hash('sha256', $twice), 'folder_id' => $home));
	check(!empty($r->data['upload_token']), "upload $n of the same new name starts");
	$up = FileUpload::load_by_token($r->data['upload_token']);
	$part = $up->part_path();
	if (!is_dir(dirname($part))) { @mkdir(dirname($part), 0777, true); }
	file_put_contents($part, $twice);
	$up->set('fup_received_bytes', strlen($twice));
	$up->set('fup_update_time', gmdate('Y-m-d H:i:s'));
	$up->save();
	$starts[$n] = $r->data['upload_token'];
}
$first = drive_upload_complete_logic(array('upload_token' => $starts[1]));
check(!empty($first->data['file']['id']), 'the first completes');
if (!empty($first->data['file']['id'])) { $made_files[] = (int)$first->data['file']['id']; }
sc_names_holder('the second completion', drive_upload_complete_logic(array('upload_token' => $starts[2])),
	'file', (int)($first->data['file']['id'] ?? 0), 'twice.txt', hash('sha256', $twice));

$beside = File::createFromBytes('beside-' . $tag, 'beside.txt', 'text/plain', $owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE, 'fil_fol_folder_id' => $home));
$made_files[] = $beside->key;
sc_names_holder('a file renamed onto it', drive_rename_logic(array(
	'entity_type' => 'file', 'entity_id' => (int)$beside->key, 'name' => 'notes.txt~')),
	'file', $held->key, 'notes.txt~', $held_sha);

// The holder is named only to a caller who may read it. A grantee given the
// one file beside it, and nothing else, may rename that file onto the name --
// the name was theirs to ask about -- but the sibling's id and hash are not.
FileAccessGrant::sync_for_entity('file', $beside->key, array($grantee->key => 'editor'), $owner->key);
$session->set_api_user($grantee->key);
$rBlind = drive_rename_logic(array(
	'entity_type' => 'file', 'entity_id' => (int)$beside->key, 'name' => 'notes.txt~'));
$session->set_api_user($owner->key);
FileAccessGrant::sync_for_entity('file', $beside->key, array(), $owner->key);
check($rBlind instanceof LogicResult && $rBlind->error !== null, 'a grantee of one file renaming it onto a sibling is refused');
check(($rBlind->data ?? null) === array('reason' => 'name_taken'),
	'and is told only that the name is taken, not what holds it', json_encode($rBlind->data ?? null));
$away = File::createFromBytes('away-' . $tag, 'notes.txt~', 'text/plain', $owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $away->key;
sc_names_holder('a file moved onto it', drive_move_logic(array(
	'entity_type' => 'file', 'entity_id' => (int)$away->key, 'parent_id' => $home)),
	'file', $held->key, 'notes.txt~', $held_sha);

// ---------------------------------------------------------------------------
section('a move or rename decided against a placement that has since changed is refused');

// A sync client says where it last saw the item (docs/drive.md, Refusal
// reasons). A device that decided a move, then slept while another device's
// move reached the server, would otherwise put the item back over that move
// unseen (soak rig run 2416).
$rA = drive_folder_create_logic(array('name' => 'MovedSinceA_' . $tag));
$rB = drive_folder_create_logic(array('name' => 'MovedSinceB_' . $tag));
$rC = drive_folder_create_logic(array('name' => 'MovedSinceC_' . $tag));
$fa = (int)$rA->data['folder']['id']; $fb = (int)$rB->data['folder']['id']; $fc = (int)$rC->data['folder']['id'];
$made_folders[] = $fa; $made_folders[] = $fb; $made_folders[] = $fc;
$roamer = File::createFromBytes('roamer-' . $tag, 'roamer.txt', 'text/plain', $owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE, 'fil_fol_folder_id' => $fa));
$made_files[] = $roamer->key;
$where = function () use ($roamer) { return (int)DriveHelper::load_file((int)$roamer->key)->get('fil_fol_folder_id'); };
$moved_since = function ($r) {
	return $r instanceof LogicResult && $r->error !== null && ($r->data ?? null) === array('reason' => 'moved_since');
};

$r = drive_move_logic(array('entity_type' => 'file', 'entity_id' => (int)$roamer->key, 'parent_id' => $fb, 'from_parent_id' => $fa));
check($r->error === null && $where() === $fb, 'a move from where the item stands lands', json_encode($r->data));
$r = drive_move_logic(array('entity_type' => 'file', 'entity_id' => (int)$roamer->key, 'parent_id' => $fc, 'from_parent_id' => $fa));
check($moved_since($r), 'a move decided while it stood in its old folder is refused as moved_since, and says nothing more', json_encode($r->data));
check($where() === $fb, 'and the newer move stands');
$r = drive_move_logic(array('entity_type' => 'file', 'entity_id' => (int)$roamer->key, 'parent_id' => $fb, 'from_parent_id' => $fa));
check($r->error === null && !empty($r->data['unchanged']), 'a move to where it already is succeeds, whatever it last saw');
$r = drive_move_logic(array('entity_type' => 'file', 'entity_id' => (int)$roamer->key, 'parent_id' => $fc));
check($r->error === null && $where() === $fc, 'a move that names no folder it came from is carried out');

$topper = File::createFromBytes('topper-' . $tag, 'topper-' . $tag . '.txt', 'text/plain', $owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));
$made_files[] = $topper->key;
$r = drive_move_logic(array('entity_type' => 'file', 'entity_id' => (int)$topper->key, 'parent_id' => $fa, 'from_parent_id' => 0));
check($r->error === null, 'a move from the top of the Drive, said as 0, lands', json_encode($r->data));

$session->set_api_user($grantee->key);
$r = drive_move_logic(array('entity_type' => 'file', 'entity_id' => (int)$roamer->key, 'parent_id' => $fa, 'from_parent_id' => $fa));
$session->set_api_user($owner->key);
check(($r->data['reason'] ?? null) === 'forbidden', 'someone who may not move it is told so, not that it moved', json_encode($r->data));

$rSub = drive_folder_create_logic(array('name' => 'Sub', 'parent_id' => $fa));
$sub = (int)$rSub->data['folder']['id']; $made_folders[] = $sub;
check(drive_move_logic(array('entity_type' => 'folder', 'entity_id' => $sub, 'parent_id' => $fb, 'from_parent_id' => $fa))->error === null,
	'a folder moves from where it stands');
check($moved_since(drive_move_logic(array('entity_type' => 'folder', 'entity_id' => $sub, 'parent_id' => $fc, 'from_parent_id' => $fa))),
	'a folder moved since is refused the same way');

// Where the move lands, under the owner's lock, the folder it leaves is read
// again: a file's conversion runs between the first read and there.
check(DriveHelper::parent_unless_moved_since('folder', $sub, $fb, $fc) === $fb, 'read again, the folder it stands in is returned');
check(DriveHelper::parent_unless_moved_since('folder', $sub, null, $fc) === $fb, 'and asked nothing, it is returned too');
check(DriveHelper::parent_unless_moved_since('folder', $sub, $fa, $fb) === $fb, 'and standing where it is going, whatever was last seen');
$threw = false;
try { DriveHelper::parent_unless_moved_since('folder', $sub, $fa, $fc); } catch (DriveMovedSinceException $e) { $threw = true; }
check($threw, 'read again elsewhere than expected, it refuses');

// The landing itself asks, with the entity as the request loaded it: another
// move lands between that load and the lock.
$stale = DriveHelper::load_file((int)$topper->key);
check(drive_move_logic(array('entity_type' => 'file', 'entity_id' => (int)$topper->key, 'parent_id' => $fb))->error === null,
	'another move lands after the request loaded the file');
$threw = false;
DriveHelper::owner_write_lock((int)$owner->key);
try {
	_drive_move_land('file', $stale, $fc, (int)$owner->key, (int)$owner->key, $fa);
} catch (DriveMovedSinceException $e) {
	$threw = true;
} finally {
	DriveHelper::owner_write_unlock((int)$owner->key);
}
check($threw, 'and the landing, asked from where the request saw it, refuses');
check((int)DriveHelper::load_file((int)$topper->key)->get('fil_fol_folder_id') === $fb, 'and writes nothing');
DriveHelper::owner_write_lock((int)$owner->key);
try {
	$landed = _drive_move_land('file', DriveHelper::load_file((int)$topper->key), $fc, (int)$owner->key, (int)$owner->key, null);
} finally {
	DriveHelper::owner_write_unlock((int)$owner->key);
}
check($landed && (int)DriveHelper::load_file((int)$topper->key)->get('fil_fol_folder_id') === $fc, 'asked nothing, the landing moves it');

$renamed = File::createFromBytes('renamed-' . $tag, 'first.txt', 'text/plain', $owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE, 'fil_fol_folder_id' => $fc));
$made_files[] = $renamed->key;
$title = function () use ($renamed) { return (string)DriveHelper::load_file((int)$renamed->key)->get('fil_title'); };
$r = drive_rename_logic(array('entity_type' => 'file', 'entity_id' => (int)$renamed->key, 'name' => 'second.txt', 'from_name' => 'first.txt'));
check($r->error === null && $title() === 'second.txt', 'a rename from the name it has lands', json_encode($r->data));
$r = drive_rename_logic(array('entity_type' => 'file', 'entity_id' => (int)$renamed->key, 'name' => 'third.txt', 'from_name' => 'first.txt'));
check($moved_since($r), 'a rename decided under its old name is refused as moved_since', json_encode($r->data));
check($title() === 'second.txt', 'and the newer name stands');
check(drive_rename_logic(array('entity_type' => 'file', 'entity_id' => (int)$renamed->key, 'name' => 'second.txt', 'from_name' => 'first.txt'))->error === null,
	'a rename to the name it already has succeeds, whatever it last saw');
check(drive_rename_logic(array('entity_type' => 'file', 'entity_id' => (int)$renamed->key, 'name' => 'fourth.txt'))->error === null && $title() === 'fourth.txt',
	'a rename that names no name it came from is carried out');
check($moved_since(drive_rename_logic(array('entity_type' => 'folder', 'entity_id' => $sub, 'name' => 'Sub2', 'from_name' => 'Elsewhere'))),
	'a folder renamed since is refused the same way');
check(drive_rename_logic(array('entity_type' => 'folder', 'entity_id' => $sub, 'name' => 'Sub2', 'from_name' => 'Sub'))->error === null,
	'and renamed from the name it has, lands');

// An encrypted file's name is inside its metadata blob, which the server cannot
// read: it is asked whether the blob it holds is the one the new blob was
// sealed from.
$blob_one = base64_encode(random_bytes(40));
$sealed = File::createFromBytes('sealed-' . $tag, 'enc-sealed', 'application/octet-stream', $owner->key,
	array('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE, 'fil_fol_folder_id' => $fc,
	'fil_protection_level' => ProtectionLevel::FORTRESS, 'fil_encrypted_metadata' => $blob_one));
$made_files[] = $sealed->key;
$stored = function () use ($sealed) { return (string)DriveHelper::load_file((int)$sealed->key)->get('fil_encrypted_metadata'); };
$blob_two = base64_encode(random_bytes(40));
$blob_three = base64_encode(random_bytes(40));
$r = drive_rename_logic(array('entity_type' => 'file', 'entity_id' => (int)$sealed->key, 'encrypted_metadata' => $blob_two, 'from_metadata_sha256' => hash('sha256', $blob_one)));
check($r->error === null && $stored() === $blob_two, 'an encrypted rename sealed from the blob it holds lands', json_encode($r->data));
$r = drive_rename_logic(array('entity_type' => 'file', 'entity_id' => (int)$sealed->key, 'encrypted_metadata' => $blob_three, 'from_metadata_sha256' => hash('sha256', $blob_one)));
check($moved_since($r), 'one sealed from the blob it held before is refused as moved_since', json_encode($r->data));
check($stored() === $blob_two, 'and the newer blob stands');
check(drive_rename_logic(array('entity_type' => 'file', 'entity_id' => (int)$sealed->key, 'encrypted_metadata' => $blob_two, 'from_metadata_sha256' => hash('sha256', $blob_one)))->error === null,
	'the blob it already holds succeeds, whatever it was sealed from');
check(drive_rename_logic(array('entity_type' => 'file', 'entity_id' => (int)$sealed->key, 'encrypted_metadata' => $blob_three, 'from_name' => 'anything'))->error === null && $stored() === $blob_three,
	'a from_name is not read for an encrypted file');
$r = drive_rename_logic(array('entity_type' => 'file', 'entity_id' => (int)$sealed->key, 'encrypted_metadata' => $blob_one, 'from_metadata_sha256' => 'not-a-hash'));
check($r->error !== null && ($r->data['reason'] ?? null) === 'invalid_request' && !empty($r->data['standing']) && $stored() === $blob_three,
	'a from_metadata_sha256 that is not a hash is a bad request, not a race', json_encode($r->data));

section('Range header parsing');

check(File::parse_range_header(null, 1000) === null, 'no Range header means no range');
check(File::parse_range_header('bytes=0-99', 1000) === array('start' => 0, 'end' => 99), 'a bounded range parses');
check(File::parse_range_header('bytes=500-', 1000) === array('start' => 500, 'end' => 999), 'an open-ended range runs to the end');
check(File::parse_range_header('bytes=-100', 1000) === array('start' => 900, 'end' => 999), 'a suffix range counts back from the end');
check(File::parse_range_header('bytes=0-5000', 1000) === array('start' => 0, 'end' => 999), 'a range past the end is clamped, not refused');
check(File::parse_range_header('bytes=1000-', 1000) === false, 'a range starting past the end is unsatisfiable');
check(File::parse_range_header('bytes=0-99', 0) === false, 'any range on an empty object is unsatisfiable');
check(File::parse_range_header('bytes=99-0', 1000) === false, 'a backwards range is unsatisfiable');
check(File::parse_range_header('bytes=0-10,20-30', 1000) === null, 'a multi-range request is served whole');
check(File::parse_range_header('items=0-10', 1000) === null, 'an unknown range unit is ignored');
check(File::parse_range_header('nonsense', 1000) === null, 'a malformed Range header is ignored');

harness_finish();
