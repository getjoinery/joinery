<?php
/** @joinery-test
 * name: pdf_seal_identity
 * tier: test-db
 * env: any
 * needs: [test-db]
 * timeout: 120
 */
/**
 * PdfSeal's stored identity: the sealed setting `pdf_seal_identity` and the
 * table of every certificate this site has sealed with.
 *
 * What matters: a mint never overwrites a value another process wrote first;
 * a renewal replaces exactly the value it judged; a value that cannot be
 * opened here is left for the sealed-secret reconciler; and a seal made
 * before a renewal is still recognised as this site's afterwards.
 *
 * Signing itself, and the checks on what the subprocess answers, are
 * tests/unit/pdf_writer_test.php.
 *
 * Run: php tests/functional/pdf_seal_identity_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$dblink = DbConnector::get_instance()->get_db_link();
$stored = function () use ($dblink): string {
	$q = $dblink->prepare('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
	$q->execute(array(PdfSeal::SETTING));
	return (string)$q->fetchColumn();
};
$store = function (string $value) use ($dblink): void {
	$q = $dblink->prepare("INSERT INTO stg_settings (stg_name, stg_value, stg_usr_user_id, stg_create_time, stg_update_time, stg_group_name)
		VALUES (?, ?, 1, NOW(), NOW(), 'general') ON CONFLICT (stg_name) DO UPDATE SET stg_value = EXCLUDED.stg_value");
	$q->execute(array(PdfSeal::SETTING, $value));
	PdfSeal::forget();
};
$rows = function () use ($dblink): array {
	return $dblink->query('SELECT psc_fingerprint, psc_retired_time, psc_valid_to FROM psc_pdf_seal_certificates ORDER BY psc_pdf_seal_certificate_id')
		->fetchAll(PDO::FETCH_ASSOC);
};
$install = new ReflectionMethod('PdfSeal', 'install');

// This suite's own start: no identity, no certificates. What the copy held
// is put back at the end: other suites seal with it.
$found = $stored();
$store('');
$dblink->exec('DELETE FROM psc_pdf_seal_certificates');

section('The declaration');

$declared = SettingsDeclarations::get(PdfSeal::SETTING);
check(is_array($declared) && !empty($declared['managed']) && !empty($declared['secret']), 'the setting is declared, managed and secret');
check(SealedSecretsDeclarations::isDeclared(PdfSeal::SETTING), 'and declared as a sealed secret, so SecretBox will seal it and the reconciler walks it');
check(strpos((string)file_get_contents(PathHelper::getIncludePath('settings.json')), '"reprovision": "PdfSeal::provisionIdentity"') !== false,
	'the reconciler\'s recipe for it is PdfSeal::provisionIdentity');
check(strpos((string)file_get_contents(PathHelper::getIncludePath('utils/update_database.php')), 'PdfSeal::provisionIdentity()') !== false,
	'update_database mints it, so no request has to');

section('The first mint');

check(PdfSeal::identity() === null && PdfSeal::usable() === false, 'with nothing stored there is no identity');
$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'seal' => true));
check($r['status'] === PdfWriter::UNAVAILABLE && strpos((string)$r['detail'], 'sealing identity') !== false,
	'and a sealed recipe is unavailable, saying what is missing', $r['status'] . ' ' . (string)$r['detail']);
check(PdfWriter::available()['seal'] === false, 'available() says so too');

check(PdfSeal::provisionIdentity() === true, 'provisionIdentity() mints one');
$first = PdfSeal::identity();
$first_blob = $stored();
check(is_array($first) && strlen($first['fingerprint']) === 64 && $first['valid_to'] - time() > 9 * 365 * 86400,
	'an identity good for about ten years', is_array($first) ? gmdate('Y-m-d', $first['valid_to']) : 'none');
check($first_blob !== '' && strpos($first_blob, 'PRIVATE KEY') === false && strpos($first_blob, 'BEGIN CERTIFICATE') === false,
	'stored sealed: neither the key nor the certificate is readable in the row');
$all = $rows();
check(count($all) === 1 && $all[0]['psc_fingerprint'] === $first['fingerprint'] && $all[0]['psc_retired_time'] === null,
	'its certificate has a row, live', json_encode($all));
check(PdfSeal::isOurs($first['fingerprint']) && PdfSeal::isOurs(strtoupper($first['fingerprint'])), 'isOurs() knows it, in either case of hex');
check(!PdfSeal::isOurs(str_repeat('0', 64)) && !PdfSeal::isOurs('not a fingerprint'), 'and does not know a stranger\'s, or a string that is not one');

check(PdfSeal::provisionIdentity() === true && $stored() === $first_blob && count($rows()) === 1,
	'running it again changes nothing: the same value, the same one row');

$r = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'seal' => true, 'seal_reason' => 'Identity test'));
check($r['status'] === PdfWriter::OK && ($r['seal']['fingerprint'] ?? '') === $first['fingerprint'] && PdfWriter::carriesSignature((string)$r['bytes']),
	'a recipe sealed with the stored identity carries its fingerprint', $r['status'] . ' ' . (string)$r['detail']);

section('A mint never overwrites what another process wrote first');

// The loser of the first-mint race: it judged the row empty, and by the time
// it writes, the winner's identity is there.
$install->invoke(null, null);
check($stored() === $first_blob, 'a mint that judged the row empty leaves a value that arrived meanwhile');
check(count($rows()) === 1, 'and its own certificate is never recorded');
PdfSeal::forget();
check((PdfSeal::identity()['fingerprint'] ?? '') === $first['fingerprint'], 'the winner\'s identity is the one in use');

section('Renewal');

check(PdfSeal::provisionIdentity($first['valid_to'] - PdfSeal::RENEW_SECONDS - 86400) === true && $stored() === $first_blob,
	'with more than a year left nothing is renewed');
check(PdfSeal::provisionIdentity($first['valid_to'] - PdfSeal::RENEW_SECONDS + 86400) === true && $stored() !== $first_blob,
	'with under a year left the identity is replaced, though the old value was live');
$second = PdfSeal::identity();
$second_blob = $stored();
check(is_array($second) && $second['fingerprint'] !== $first['fingerprint'], 'the new identity is a new certificate');
$all = $rows();
check(count($all) === 2 && $all[0]['psc_fingerprint'] === $first['fingerprint'] && $all[0]['psc_retired_time'] !== null
	&& $all[1]['psc_fingerprint'] === $second['fingerprint'] && $all[1]['psc_retired_time'] === null,
	'the old certificate\'s row is retired and the new one\'s is live', json_encode($all));
check(PdfSeal::isOurs($first['fingerprint']) && PdfSeal::isOurs($second['fingerprint']), 'a seal made before the renewal is still this site\'s');

// The loser of a renewal race: it judged the first value, and the second is
// already in place.
$install->invoke(null, $first_blob);
check($stored() === $second_blob, 'a renewal that judged a value since replaced changes nothing: the winner\'s stands');
check(count($rows()) === 2, 'and records no certificate');

section('A value that cannot be opened here');

$store('not a sealed value at all');
check(PdfSeal::identity() === null, 'is no identity');
check(PdfSeal::provisionIdentity() === false && $stored() === 'not a sealed value at all',
	'and provisionIdentity() leaves it: clearing a dead value is the reconciler\'s decision');
check(PdfSeal::isOurs($first['fingerprint']) && PdfSeal::isOurs($second['fingerprint']), 'the certificates this site sealed with are still known');
// What the reconciler does next: clear it, then call the recipe.
$store('');
check(PdfSeal::provisionIdentity() === true && PdfSeal::identity() !== null, 'once cleared, the recipe mints a fresh identity');
$all = $rows();
check(count($all) === 3 && $all[1]['psc_retired_time'] !== null && $all[2]['psc_retired_time'] === null, 'the one before it is retired, and all three are kept', json_encode($all));

// Leave the test database as a fresh copy has it: the identity the copy
// carried, and no certificate rows.
$store($found);
$dblink->exec('DELETE FROM psc_pdf_seal_certificates');

harness_finish();
