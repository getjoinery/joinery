<?php
/** @joinery-test
 * name: recovery_key_root_record
 * tier: test-db
 * env: any
 * needs: [test-db]
 * covers: [public_html/includes/BackupRecoveryKey.php, public_html/includes/BackupEnvelope.php, public_html/includes/RecoveryKeySetupPanel.php]
 */
/**
 * Backups seal to root's record of the recovery key, not to the settings row.
 *
 * The web tier can write the settings table, and a key's "proof" there is a
 * hash of the key, also a setting. Read from the settings alone, a database
 * write could put in a key of its own; the next backup, which carries the
 * site's config (secret_box_key included), would be sealed to it and sent to
 * whatever storage a management node the web tier paired with names. So where
 * the agent keeps root's record (/etc/joinery-agent/recovery_key.json), that is
 * the key every backup seals to (BackupRecoveryKey::public_key()).
 *
 * Pins: a record naming another database does not apply; with no record, the settings key as before; with one, the record, even
 * when the settings hold another proven key (a change waiting for confirmation,
 * or a swap); the envelope's recovery recipient is the record; a record that is
 * writable beyond its owner, in a folder writable beyond its owner, not owned
 * by the expected user, a link, or not a key, fails closed.
 *
 * Run: php tests/run.php test-db --filter=recovery_key_root_record
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();

function rkr_put_setting($name, $value) {
	global $db;
	$q = $db->prepare('UPDATE stg_settings SET stg_value = ? WHERE stg_name = ?');
	$q->execute(array($value, $name));
	if ($q->rowCount() === 0) {
		$q = $db->prepare('INSERT INTO stg_settings (stg_name, stg_value, stg_group_name) VALUES (?, ?, ?)');
		$q->execute(array($name, $value, 'backups'));
	}
}

/** A proven key in the settings, as the web tier could write it. */
function rkr_settings_key(string $pub): void {
	rkr_put_setting(BackupRecoveryKey::PUBLIC_KEY_SETTING, base64_encode($pub));
	rkr_put_setting(BackupRecoveryKey::PROOF_SETTING, hash('sha256', $pub));
}

/** Root's record as the agent writes it. */
function rkr_record(string $path, string $pub, int $mode = 0644): void {
	@unlink($path);
	file_put_contents($path, json_encode(array('public_key' => base64_encode($pub), 'fingerprint' => hash('sha256', $pub),
		'pinned_time' => gmdate('Y-m-d H:i:s'), 'how' => 'first seen')));
	chmod($path, $mode);
}

function rkr_refused(): ?string {
	try {
		BackupRecoveryKey::public_key();
		return null;
	} catch (BackupRecoveryKeyException $e) {
		return $e->getMessage();
	}
}

$dir = harness_scratch_dir('recovery_key_root_record') . '/agent';
@mkdir($dir, 0755, true);
chmod($dir, 0755);
$path = $dir . '/recovery_key.json';
$me = getmyuid();
BackupRecoveryKey::useRootRecordForTest($path, $me);
harness_defer(function () {
	BackupRecoveryKey::useRootRecordForTest(null);
});

$honest = (new XWing())->publicKey(random_bytes(32));
$swapped = (new XWing())->publicKey(random_bytes(32));

try {
	section('With no record, the settings key as before');

	rkr_settings_key($honest);
	check(BackupRecoveryKey::public_key() === $honest, 'no record: the proven settings key');
	check(BackupRecoveryKey::pending_change() === false, 'and nothing is pending');

	section('With a record, the record');

	rkr_record($path, $honest);
	check(BackupRecoveryKey::public_key() === $honest, 'the record and the settings agree: that key');
	rkr_settings_key($swapped);
	check(BackupRecoveryKey::public_key() === $honest, 'a key swapped into the settings, with its proof, is not sealed to: the record is');
	check(BackupEnvelope::recipients()[0]['pub'] === $honest, 'every backup\'s recovery recipient is the record');
	check(BackupRecoveryKey::pending_change() === true, 'and the page says a change waits for confirmation');
	rkr_put_setting(BackupRecoveryKey::PUBLIC_KEY_SETTING, '');
	rkr_put_setting(BackupRecoveryKey::PROOF_SETTING, '');
	check(BackupRecoveryKey::public_key() === $honest, 'settings emptied: still the record');
	rkr_settings_key($honest);

	section('A record is its own database\'s');

	file_put_contents($path, json_encode(array('public_key' => base64_encode($honest), 'fingerprint' => hash('sha256', $honest),
		'database' => 'another_database')));
	chmod($path, 0644);
	rkr_settings_key($swapped);
	check(BackupRecoveryKey::public_key() === $swapped, 'a record naming another database does not apply here');
	file_put_contents($path, json_encode(array('public_key' => base64_encode($honest), 'fingerprint' => hash('sha256', $honest),
		'database' => (string)Globalvars::get_instance()->config_file_setting('dbname'))));
	check(BackupRecoveryKey::public_key() === $honest, 'one naming this site\'s database does');
	rkr_settings_key($honest);

	section('A record root alone may not have written fails closed');

	rkr_record($path, $honest, 0664);
	check(strpos((string)rkr_refused(), 'someone other than root') !== false, 'a record writable by its group refuses');
	rkr_record($path, $honest, 0646);
	check(rkr_refused() !== null, 'a record writable by others refuses');
	rkr_record($path, $honest);
	chmod($dir, 0775);
	check(rkr_refused() !== null, 'a record in a folder others could write refuses');
	chmod($dir, 0755);
	BackupRecoveryKey::useRootRecordForTest($path, $me + 1);
	check(strpos((string)rkr_refused(), 'not owned by root') !== false, 'a record owned by anyone but root refuses');
	BackupRecoveryKey::useRootRecordForTest($path, $me);
	file_put_contents($path, json_encode(array('public_key' => base64_encode($honest), 'fingerprint' => str_repeat('0', 64))));
	check(rkr_refused() !== null, 'a record whose fingerprint is not its key refuses');
	@unlink($path);
	$elsewhere = $dir . '/elsewhere.json';
	rkr_record($elsewhere, $swapped);
	symlink($elsewhere, $path);
	check(strpos((string)rkr_refused(), 'not a regular file') !== false, 'a record that is a link refuses');
	@unlink($path);
	@unlink($elsewhere);
	check(BackupRecoveryKey::public_key() === $honest, '(setup) the record gone, the settings key again');

	section('A record the site cannot reach is not "no record" (reviewer2 V1, V2)');

	rkr_record($path, $honest);
	rkr_settings_key($swapped);
	chmod($dir, 0700);
	chmod($dir, 0300);   // the site's user may not read the folder
	check(strpos((string)rkr_refused(), '1.142.0') !== false, 'a folder the site cannot read refuses, naming the agent version');
	chmod($dir, 0755);
	chmod($path, 0200);
	check(strpos((string)rkr_refused(), '1.142.0') !== false, 'a record the site cannot read (an old agent\'s 0600) refuses, naming the agent version');
	chmod($path, 0644);
	check(BackupRecoveryKey::public_key() === $honest, '(setup) readable again, the record');
	rkr_settings_key($honest);
} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
