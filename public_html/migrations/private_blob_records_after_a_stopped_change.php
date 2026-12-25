<?php
/**
 * A Drive file whose level change stopped between its new bytes and their
 * record, and was then finished by a pass from before 12-23, kept the record
 * of the bytes it replaced: their length, and their hash. Served whole it is
 * refused as cut, and fetched back from the file store it is refused too. Each
 * such record is given the length of the bytes it stands for and no hash, as a
 * whole rewrite leaves it (DriveSealed::recordBlobLength()). Two shapes:
 *
 * - A raise: a Private row whose blob records no more bytes than its
 *   plaintext, which a container never is. The bytes say which it is: a
 *   container is such a record, and plaintext is a lower still under way,
 *   which the next pass finishes and is left to.
 * - A lower: a Standard Drive row over plaintext whose blob records exactly
 *   the length that plaintext seals to (SealedFileContainer::cipherSizeFor()).
 *
 * Bytes only the file store holds cannot be read here, and a record another
 * file shares is not changed: with its hash cleared, the other file would be
 * served as it lies. Both are named in the log and left as they are.
 *
 * Idempotent: every record it sets matches its bytes.
 */
function private_blob_records_after_a_stopped_change() {
	$db = DbConnector::get_instance()->get_db_link();
	$set = $db->prepare('UPDATE fbb_file_blobs SET fbb_size_bytes = ?, fbb_sha256 = NULL WHERE fbb_file_blob_id = ?');
	$set_count = 0;
	$not_here = array();
	$shared = array();

	$q = $db->query("SELECT f.fil_file_id, b.fbb_file_blob_id, b.fbb_reference_count
		FROM fil_files f JOIN fbb_file_blobs b ON b.fbb_file_blob_id = f.fil_fbb_file_blob_id
		WHERE f.fil_protection_level = 'private' AND f.fil_plain_size_bytes IS NOT NULL
		AND b.fbb_size_bytes <= f.fil_plain_size_bytes");
	foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$blob = new FileBlob((int)$row['fbb_file_blob_id'], true);
		$path = $blob->get('fbb_storage_driver') === 'cloud' ? '' : (string)$blob->filesystem_path('original');
		clearstatcache(true, $path);
		if ($path === '' || !is_file($path)) {
			$not_here[] = (int)$row['fil_file_id'];
			continue;
		}
		if (!SealedFileContainer::looksSealed($path)) {
			continue;
		}
		if ((int)$row['fbb_reference_count'] > 1) {
			$shared[] = (int)$row['fil_file_id'];
			continue;
		}
		$set->execute(array((int)filesize($path), (int)$row['fbb_file_blob_id']));
		$set_count++;
	}

	$q = $db->prepare("SELECT f.fil_file_id, b.fbb_file_blob_id, b.fbb_size_bytes, b.fbb_reference_count
		FROM fil_files f JOIN fbb_file_blobs b ON b.fbb_file_blob_id = f.fil_fbb_file_blob_id
		WHERE f.fil_protection_level = ? AND f.fil_source = ?
		AND (b.fbb_storage_driver IS NULL OR b.fbb_storage_driver <> 'cloud')");
	$q->execute(array(ProtectionLevel::STANDARD, File::SOURCE_DRIVE));
	foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$path = (string)(new FileBlob((int)$row['fbb_file_blob_id'], true))->filesystem_path('original');
		clearstatcache(true, $path);
		if ($path === '' || !is_file($path)) {
			continue;
		}
		$actual = (int)filesize($path);
		$recorded = (int)$row['fbb_size_bytes'];
		if ($actual === $recorded || SealedFileContainer::cipherSizeFor($actual) !== $recorded
				|| SealedFileContainer::looksSealed($path)) {
			continue;
		}
		if ((int)$row['fbb_reference_count'] > 1) {
			$shared[] = (int)$row['fil_file_id'];
			continue;
		}
		$set->execute(array($actual, (int)$row['fbb_file_blob_id']));
		$set_count++;
	}

	if ($not_here) {
		error_log('private_blob_records_after_a_stopped_change: the bytes of Private file(s) '
			. implode(', ', $not_here) . ' are not on this disk, so their record was not checked.');
	}
	if ($shared) {
		error_log('private_blob_records_after_a_stopped_change: the record of file(s) ' . implode(', ', $shared)
			. ' does not match their bytes, but another file shares it, so it was left as it is:'
			. ' set right, the other file would be served these bytes as its own.');
	}
	$left = count($not_here) + count($shared);
	echo "  Set the record of $set_count Drive file(s) to the bytes they hold"
		. ($left ? "; $left left as they are (see the log)" : '') . ".\n";
	return true;
}
