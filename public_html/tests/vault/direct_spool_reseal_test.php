<?php
/** @joinery-test
 * name: direct_spool_reseal
 * tier: db
 * env: dev-only
 * needs: []
 * timeout: 120
 *
 * A held Direct delivery's sealed parts are sealed STRAIGHT to the recipient's
 * vault keypair — no per-item DEK to re-wrap — so a key rotation must re-seal
 * the bytes themselves. Without it, retiring the old generation would orphan
 * every held delivery: the drain would fail at the next unlock, nothing would
 * bounce, and the delivery would expire quietly under spool retention.
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../lib/vault_fixtures.php');
require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectSpoolDrain.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectSpoolService.php'));
require_once(PathHelper::getIncludePath('includes/joinery_direct/DirectProtocol.php'));
require_once(PathHelper::getIncludePath('data/direct_spool_class.php'));
require_once(PathHelper::getIncludePath('data/direct_spool_parts_class.php'));
require_once(PathHelper::getIncludePath('data/files_class.php'));

if (!extension_loaded('sodium')) {
	harness_skip('sodium extension unavailable');
	harness_finish();
}

$user = make_user('SpoolReseal');
$user_id = (int)$user->key;

// Generation 1 (draining) and generation 2 (target) keypairs.
$old_pair = (new SealedBox())->generateKeypair();
$old_public = $old_pair['public'];
$old_secret = vault_fixture_key($old_pair['secret']);
$new_pair = (new SealedBox())->generateKeypair();
$new_public = $new_pair['public'];
$new_secret = vault_fixture_key($new_pair['secret']);

$crypto = new VaultCrypto();

function spool_row(int $user_id, int $generation, string $state): DirectSpool {
	$spool = new DirectSpool(NULL);
	$spool->set('jdp_kind', 'mail');
	$spool->set('jdp_nonce', bin2hex(random_bytes(16)));
	$spool->set('jdp_sender_address', 'sender@example.org');
	$spool->set('jdp_sender_domain', 'example.org');
	$spool->set('jdp_recipient', 'member@example.com');
	$spool->set('jdp_domain', 'example.com');
	$spool->set('jdp_usr_user_id', $user_id);
	$spool->set('jdp_manifest', '{}');
	$spool->set('jdp_key_generation', $generation);
	$spool->set('jdp_state', $state);
	$spool->save();
	harness_register_model('DirectSpool', (int)$spool->key);
	return $spool;
}

function spool_part_raw(int $part_id): array {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		'SELECT * FROM jda_direct_spool_parts WHERE jda_direct_spool_part_id = ?');
	$q->execute(array($part_id));
	return $q->fetch(PDO::FETCH_ASSOC) ?: array();
}

// ---------------------------------------------------------------------------
section('A held delivery re-seals: inline part, file-backed part, plaintext part');
// ---------------------------------------------------------------------------
$spool = spool_row($user_id, 1, DirectSpool::STATE_HELD);

$body_plain = 'A sealed body the sender wrote. ' . bin2hex(random_bytes(32));
$body_sealed = $crypto->sealBulkDelivery($body_plain, $old_public);
DirectSpoolService::storeRelayedPart((int)$spool->key, 0,
	array('role' => 'body_text', 'content_type' => 'text/plain'),
	$body_sealed, true, DirectProtocol::hashBytes($body_sealed), $user_id);

// Big enough for the file store (> DirectSpoolPart::INLINE_MAX_BYTES).
$attachment_plain = random_bytes(DirectSpoolPart::INLINE_MAX_BYTES + 4096);
$attachment_sealed = $crypto->sealBulkDelivery($attachment_plain, $old_public);
DirectSpoolService::storeRelayedPart((int)$spool->key, 1,
	array('role' => 'attachment', 'content_type' => 'application/octet-stream', 'filename' => 'blob.bin'),
	$attachment_sealed, true, DirectProtocol::hashBytes($attachment_sealed), $user_id);

// A part that arrived plaintext-over-TLS (no key was discoverable) — untouched.
$plain_part_bytes = 'no seal on this one';
DirectSpoolService::storeRelayedPart((int)$spool->key, 2,
	array('role' => 'attachment', 'content_type' => 'text/plain', 'filename' => 'note.txt'),
	$plain_part_bytes, false, DirectProtocol::hashBytes($plain_part_bytes), $user_id);

$parts_before = DirectSpoolPart::forSpool((int)$spool->key);
check(count($parts_before) === 3, 'the delivery holds its three parts');
$old_attachment_file_id = intval($parts_before[1]->get('jda_fil_file_id'));
check($old_attachment_file_id > 0, 'the large part went to the file store');

// A held delivery for a DIFFERENT generation must be left alone.
$other = spool_row($user_id, 7, DirectSpool::STATE_HELD);
$other_plain = 'sealed on another generation';
$other_sealed = $crypto->sealBulkDelivery($other_plain, $new_public);
DirectSpoolService::storeRelayedPart((int)$other->key, 0,
	array('role' => 'body_text', 'content_type' => 'text/plain'),
	$other_sealed, true, DirectProtocol::hashBytes($other_sealed), $user_id);

// Its names are sealed when it starts waiting, and follow the key.
$named = spool_row($user_id, 1, DirectSpool::STATE_HELD);
$named->set('jdp_manifest', json_encode(array(array('role' => 'attachment', 'filename' => 'lab-results.pdf', 'content_type' => 'application/pdf', 'content_id' => '', 'size' => 5))));
$named->save();
$named_sealed = $crypto->sealBulkDelivery(random_bytes(DirectSpoolPart::INLINE_MAX_BYTES + 10), $old_public);
DirectSpoolService::storeRelayedPart((int)$named->key, 0,
	array('role' => 'attachment', 'content_type' => 'application/pdf', 'filename' => 'lab-results.pdf'),
	$named_sealed, true, DirectProtocol::hashBytes($named_sealed), $user_id);
DirectSpoolService::sealNames($named, $old_public);
$named_part = DirectSpoolPart::forSpool((int)$named->key)[0];
$named_file = new File((int)$named_part->get('jda_fil_file_id'), TRUE);
$readable = json_encode(array(spool_part_raw((int)$named_part->key), $named->get('jdp_manifest'), $named_file->get('fil_title'), $named_file->get('fil_name')));
check(strpos($readable, 'lab-results') === false && strpos($readable, 'application\/pdf') === false && strpos($readable, 'application\\/pdf') === false,
	'a waiting delivery shows no attachment name or type', $readable);
check($named->openNames($old_secret)[0]['filename'] === 'lab-results.pdf', 'its recipient\'s key opens them');

// As a rotation runs it: in the member's own request, at level 0.
$signed = array($_SESSION['loggedin'] ?? null, $_SESSION['usr_user_id'] ?? null, $_SESSION['permission'] ?? null);
list($_SESSION['loggedin'], $_SESSION['usr_user_id'], $_SESSION['permission']) = array(1, $user_id, 0);
DirectSpoolDrain::resealForUser($user_id, $old_secret, 1, $new_public, 2);
list($_SESSION['loggedin'], $_SESSION['usr_user_id'], $_SESSION['permission']) = $signed;
$named->load();
check($named->openNames($new_secret)[0] === array('filename' => 'lab-results.pdf', 'content_id' => '', 'content_type' => 'application/pdf'),
	'after a key rotation the new key opens them');

$spool_after = new DirectSpool((int)$spool->key, TRUE);
check((int)$spool_after->get('jdp_key_generation') === 2, 'the delivery moved to the new generation');

$parts_after = DirectSpoolPart::forSpool((int)$spool->key);
$body_after = $parts_after[0]->bytes();
check($body_after !== $body_sealed, 'the inline sealed bytes were rewritten');
check($crypto->openBulkDelivery($body_after, $new_secret) === $body_plain,
	'and open with the NEW secret to the same plaintext');
$old_opens = true;
try {
	$crypto->openBulkDelivery($body_after, $old_secret);
} catch (Throwable $e) {
	$old_opens = false;
}
check(!$old_opens, 'the old secret no longer opens them — the re-seal is real, not a copy');
check((string)spool_part_raw((int)$parts_after[0]->key)['jda_hash'] === DirectProtocol::hashBytes($body_after),
	'the stored hash describes the stored bytes');

$new_attachment_file_id = intval($parts_after[1]->get('jda_fil_file_id'));
check($new_attachment_file_id > 0 && $new_attachment_file_id !== $old_attachment_file_id,
	'the file-backed part points at a new file');
check($crypto->openBulkDelivery($parts_after[1]->bytes(), $new_secret) === $attachment_plain,
	'whose bytes open with the new secret to the original attachment');
$gone = DbConnector::get_instance()->get_db_link()->prepare(
	'SELECT 1 FROM fil_files WHERE fil_file_id = ?');
$gone->execute(array($old_attachment_file_id));
check($gone->fetchColumn() === false, 'and the superseded file is gone');

check($parts_after[2]->bytes() === $plain_part_bytes, 'the plaintext part is byte-identical — nothing to re-seal');

$other_after = new DirectSpool((int)$other->key, TRUE);
check((int)$other_after->get('jdp_key_generation') === 7, 'a delivery on another generation was not touched');
check(DirectSpoolPart::forSpool((int)$other->key)[0]->bytes() === $other_sealed, 'nor were its bytes');

// ---------------------------------------------------------------------------
section('Failure is loud: an unopenable part refuses the whole ceremony');
// ---------------------------------------------------------------------------
$broken = spool_row($user_id, 3, DirectSpool::STATE_HELD);
$garbage = random_bytes(64); // claims sealed, opens under nothing
DirectSpoolService::storeRelayedPart((int)$broken->key, 0,
	array('role' => 'body_text', 'content_type' => 'text/plain'),
	$garbage, true, DirectProtocol::hashBytes($garbage), $user_id);

$threw = false;
try {
	DirectSpoolDrain::resealForUser($user_id, $old_secret, 3, $new_public, 4);
} catch (RuntimeException $e) {
	$threw = true;
}
check($threw, 'the callback throws, so the ceremony refuses to retire the old generation');
$broken_after = new DirectSpool((int)$broken->key, TRUE);
check((int)$broken_after->get('jdp_key_generation') === 3,
	'and the failed delivery still sits on its old generation, to be retried');
check(DirectSpoolPart::forSpool((int)$broken->key)[0]->bytes() === $garbage,
	'with its bytes untouched — the per-delivery transaction rolled back');

// ---------------------------------------------------------------------------
section('A large part\'s file goes with the part, however the delivery ends');
// ---------------------------------------------------------------------------
/** A held delivery with one part too large for its row. @return array{0:DirectSpool, 1:int} it and the part's file */
$with_file = function (int $owner_id) use ($crypto, $new_public): array {
	$row = spool_row($owner_id, 2, DirectSpool::STATE_HELD);
	$bytes = $crypto->sealBulkDelivery(random_bytes(DirectSpoolPart::INLINE_MAX_BYTES + 32), $new_public);
	DirectSpoolService::storeRelayedPart((int)$row->key, 0, array('role' => 'attachment', 'content_type' => 'application/pdf', 'filename' => 'scan.pdf'),
		$bytes, true, DirectProtocol::hashBytes($bytes), $owner_id);
	$file_id = (int)DirectSpoolPart::forSpool((int)$row->key)[0]->get('jda_fil_file_id');
	harness_register_model('File', $file_id);
	return array($row, $file_id);
};
$there = function (int $file_id): bool { return (bool)(new File($file_id, TRUE))->key; };

list($row, $file_id) = $with_file($user_id);
$blob_id = (int)(new File($file_id, TRUE))->get('fil_fbb_file_blob_id');
$was = $there($file_id);
DirectSpoolService::dropParts($row);
check($was && !$there($file_id) && !(new FileBlob($blob_id, TRUE))->key, 'a delivery taken in: its file is gone, and the stored bytes with it');

list($row, $file_id) = $with_file($user_id);
(new DirectSpool((int)$row->key, TRUE))->permanent_delete();
check(!$there($file_id), 'one refused or expired: gone');

$leaver = make_user('SpoolLeaver');
list($row, $file_id) = $with_file((int)$leaver->key);
$leaver->permanent_delete();
check(!$there($file_id) && !(new DirectSpool((int)$row->key, TRUE))->key, 'one whose recipient is removed: gone, not handed to another account');

list($row, $file_id) = $with_file($user_id);
(new File($file_id, TRUE))->permanent_delete();
check(!$there($file_id) && DirectSpoolPart::forSpool((int)$row->key) === array(), 'the file deleted by itself takes the part along');

// A process that was killed between storing a file and naming it, or between
// naming a newer one and removing the old.
$store = function (string $name, array $set) use ($user_id): int {
	$f = File::createFromBytes(random_bytes(64), $name, 'application/octet-stream', $user_id, $set + array('fil_private' => true));
	harness_register_model('File', (int)$f->key);
	return (int)$f->key;
};
$age = function (int $file_id): int { File::updateColumns($file_id, array('fil_create_time' => gmdate('Y-m-d H:i:s', time() - 2 * 86400))); return $file_id; };
list(, $named_id) = $with_file($user_id);
$age($named_id);
check((new File($named_id, TRUE))->get('fil_source') === File::SOURCE_DIRECT_PART && in_array(File::SOURCE_DIRECT_PART, File::internal_sources(), true),
	'a part\'s file says what made it, and no page lists it');
$stray = $age($store(DirectSpoolPart::STORED_NAME, array('fil_source' => File::SOURCE_DIRECT_PART)));
$unstamped = $age($store(DirectSpoolPart::STORED_NAME, array()));
$fresh = $store(DirectSpoolPart::STORED_NAME, array('fil_source' => File::SOURCE_DIRECT_PART));
$upload = $age($store(DirectSpoolPart::STORED_NAME, array('fil_source' => File::SOURCE_USER_UPLOAD)));
$named_alike = $age($store('direct-part list.pdf', array()));
$swept = DirectSpool::purgeSpool();
check(!$there($stray) && !$there($unstamped) && $swept['removed'] >= 2, 'the sweep takes a file no part names, also one from before its source was stamped', json_encode($swept));
check($there($named_id) && $there($fresh), 'and leaves one a waiting delivery names and one stored today', json_encode(array($there($named_id), $there($fresh))));
check($there($upload) && $there($named_alike), 'and a person\'s file: an upload of the same name, or one whose name starts with it',
	json_encode(array($there($upload), $there($named_alike))));

harness_finish();
?>
