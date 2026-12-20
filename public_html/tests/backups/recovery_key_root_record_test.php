<?php
/** @joinery-test
 * name: recovery_key_root_record
 * tier: test-db
 * env: any
 * needs: [test-db]
 * covers: [public_html/includes/BackupRecoveryKey.php, public_html/adm/admin_backups.php, public_html/includes/BackupEnvelope.php, public_html/includes/RecoveryKeySetupPanel.php, public_html/includes/management_api/stats_handler.php, maintenance_scripts/sysadmin_tools/set_recovery_key.php, public_html/plugins/server_manager/includes/JobResultProcessor.php]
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
 * by the expected user, a link, or not a key, fails closed. key_report() names
 * the same key (B4): its fingerprint and public half are the record's, and an
 * unusable record is reported invalid, so a management node keeps the key a
 * backup seals to, or none.
 *
 * Run: php tests/run.php test-db --filter=recovery_key_root_record
 *
 * @version 1.2 - the pending-change notice every verified-key surface shows (RecoveryKeySetupPanel::pending_change_notice)
 * @version 1.1 - key_report() is the key backups seal to (B4)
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
	check(RecoveryKeySetupPanel::pending_change_notice('x') === '', 'and no notice is shown');

	section('With a record, the record');

	rkr_record($path, $honest);
	check(BackupRecoveryKey::public_key() === $honest, 'the record and the settings agree: that key');
	rkr_settings_key($swapped);
	check(BackupRecoveryKey::public_key() === $honest, 'a key swapped into the settings, with its proof, is not sealed to: the record is');
	check(BackupEnvelope::recipients()[0]['pub'] === $honest, 'every backup\'s recovery recipient is the record');
	check(BackupRecoveryKey::pending_change() === true, 'and the page says a change waits for confirmation');
	$notice = RecoveryKeySetupPanel::pending_change_notice('newkeyfpr');
	check(strpos($notice, 'Backups still seal to your previous key') !== false
		&& strpos($notice, substr(hash('sha256', $honest), 0, 16)) !== false,
		'the notice every verified-key surface shows names the record\'s key as the one backups seal to');
	$ready = function (): string {
		ob_start();
		(new ReflectionMethod('RecoveryKeySetupPanel', 'renderReady'))->invoke(null, array('fingerprint' => 'newkeyfpr'));
		return (string)ob_get_clean();
	};
	check(strpos($ready(), 'opens every backup') === false && strpos($ready(), 'after the change to it is confirmed') !== false,
		'and the verified line does not say the new key opens backups it does not');
	rkr_put_setting(BackupRecoveryKey::PUBLIC_KEY_SETTING, '');
	rkr_put_setting(BackupRecoveryKey::PROOF_SETTING, '');
	check(BackupRecoveryKey::public_key() === $honest, 'settings emptied: still the record');
	rkr_settings_key($honest);
	check(strpos($ready(), 'opens every backup this site makes') !== false, 'with nothing waiting it says so plainly');

	section('A data root sealed to this key is recognised by the whole fingerprint');

	$status = $dir . '/data-root.status';
	file_put_contents($status, "backing=luks-file\nencrypted=1\nrecipient_fingerprint=" . hash('sha256', $honest) . "\nrecipient_set_by=site\n");
	DataRootStatus::useStatusFileForTest($status);
	$rotate = function (): string {
		ob_start();
		try {
			(new ReflectionMethod('RecoveryKeySetupPanel', 'renderRotate'))->invoke(null, new AdminPage(), BackupRecoveryKey::setup_state());
		} finally { $html = (string)ob_get_clean(); }
		return $html;
	};
	$card = function (): string { return (string)BackupReadinessItems::items()[0]['protects']; };
	check(strpos($rotate(), 'Could someone else have seen the current key?') !== false, 'rotating the key asks whether the old one could have been seen');
	check(strpos($card(), 'opens this server\'s encrypted data root') !== false, 'and its card says it opens the data root too');
	rkr_settings_key($swapped);
	check(strpos($rotate(), 'Could someone else have seen the current key?') !== false
		&& strpos($rotate(), 'current key (' . substr(hash('sha256', $honest), 0, 16)) !== false,
		'while a change waits, the current key is still the one in use');
	check(strpos($card(), 'encrypted data root') === false, 'and the new key\'s card does not claim the data root');
	rkr_settings_key($honest);
	DataRootStatus::useStatusFileForTest(null);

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

	section('The report is the key backups seal to (B4)');

	// What a management node keeps from each report path: the stats call's
	// fields, and the RECOVERY_KEY= line set_recovery_key.php prints.
	$parse = new ReflectionMethod('JobResultProcessor', 'parse_recovery_key_token');
	$keep  = new ReflectionMethod('JobResultProcessor', 'recovery_public_key_of');
	$kept_from = function (array $r) use ($parse, $keep) {
		$stats = array('backup_recovery_state' => $r['state'], 'backup_recovery_fpr' => $r['fingerprint']);
		if ($r['public_key'] !== '') {
			$stats['backup_recovery_public_key'] = $r['public_key'];
		}
		$line = 'RECOVERY_KEY=already fpr=' . $r['fingerprint'] . ' proven=' . ($r['state'] === 'proven' ? '1' : '0')
			. ($r['public_key'] !== '' ? ' pub=' . $r['public_key'] : '') . "\n";
		$parsed = $parse->invoke(null, $line);
		return array($keep->invoke(null, $stats), is_array($parsed) ? $keep->invoke(null, $parsed) : null);
	};

	rkr_record($path, $honest);
	rkr_settings_key($swapped);
	$r = BackupRecoveryKey::key_report();
	check($r['state'] === 'proven' && $r['fingerprint'] === hash('sha256', $honest), 'record and settings differ: the record\'s fingerprint', json_encode(array($r['state'], $r['fingerprint'])));
	check($r['public_key'] === base64_encode($honest), 'and the record\'s public half');
	check($r['fingerprint'] === hash('sha256', (string)base64_decode($r['public_key'], true)), 'the fingerprint names the public key it travels with');
	check(BackupRecoveryKey::pending_change() === true, 'and the page says a change waits for confirmation');
	check($kept_from($r) === array(base64_encode($honest), base64_encode($honest)), 'a management node keeps the record from both the stats call and the report line');

	rkr_put_setting(BackupRecoveryKey::PUBLIC_KEY_SETTING, '');
	rkr_put_setting(BackupRecoveryKey::PROOF_SETTING, '');
	$r = BackupRecoveryKey::key_report();
	check($r['state'] === 'proven' && $r['fingerprint'] === hash('sha256', $honest),
		'no settings key: the record, proven');

	rkr_put_setting(BackupRecoveryKey::PUBLIC_KEY_SETTING, base64_encode($swapped));
	$r = BackupRecoveryKey::key_report();
	check($r['state'] === 'proven' && $r['public_key'] === base64_encode($honest),
		'an unproven settings key: the record, proven');

	rkr_settings_key($honest);
	rkr_record($path, $honest, 0664);
	$r = BackupRecoveryKey::key_report();
	check($r['state'] === 'invalid' && $r['fingerprint'] === '' && $r['public_key'] === '' && $r['error'] !== '',
		'a record root alone may not have written: invalid, no key named', json_encode($r));
	check($kept_from($r) === array(null, null), 'and a management node keeps no key from it');
	rkr_record($path, $honest);
	chmod($path, 0200);
	$r = BackupRecoveryKey::key_report();
	check($r['state'] === 'invalid' && strpos($r['error'], '1.142.0') !== false, 'a record the site cannot read: invalid, naming the agent version');
	chmod($path, 0644);

	@unlink($path);
	rkr_settings_key($swapped);
	$r = BackupRecoveryKey::key_report();
	check($r['state'] === 'proven' && $r['public_key'] === base64_encode($swapped),
		'no record: the proven settings key');
	check($kept_from($r) === array(base64_encode($swapped), base64_encode($swapped)), 'and a management node keeps it');
	rkr_put_setting(BackupRecoveryKey::PROOF_SETTING, '');
	$r = BackupRecoveryKey::key_report();
	check($r['state'] === 'unproven' && $r['fingerprint'] === hash('sha256', $swapped) && $r['public_key'] === '',
		'no record, unproven settings key: unproven, no public half');
	rkr_settings_key($honest);
} catch (Throwable $e) {
	check(false, 'unexpected exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
