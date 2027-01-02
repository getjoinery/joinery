<?php
/** @joinery-test
 * name: release_log_entries
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * What the database remembers about logged releases (spec
 * release_transparency, WP3; reviewer2 B3, B4):
 *
 *   - every logged statement is on record (ReleaseLogEntry), and a version
 *     once logged is spent
 *   - previous() is the newest release row holding a statement
 *   - that row counts only when this site signed it, whoever wrote the
 *     database; and a set of package fixes stands on it only while its keys
 *     are the ones root recorded for the site
 *   - unfinished() names a release row newer than that holding none: a
 *     publish that stopped between logging and recording; before any release
 *     is logged it names nothing
 *
 * Rows go to the test database and are deleted.
 *
 * Run: php tests/run.php --only=plugins/server_manager/tests/release_log_entries_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/release_log_fixtures.php');
harness_boot();
harness_test_mode();
// A site root with no record of trusted keys: an origin before its first publish as root.
$bare = harness_scratch_dir('rle_bare');

$db = DbConnector::get_instance()->get_db_link();
$db->exec("DELETE FROM rle_release_log_entries WHERE rle_version LIKE '97.%'");
$db->exec("DELETE FROM upg_upgrades WHERE upg_major_version = 97");

/** A statement document as publish writes it, with a stand-in envelope. */
function rle_doc($index, $tag) {
	return json_encode(array('format' => 1,
		'envelope' => array('payload' => base64_encode(json_encode(array('version' => $tag, 'keys_installed' => array())))),
		'entry' => array('log_origin' => 'log.example.test', 'log_index' => $index), 'key_chain' => array()));
}
function rle_row($patch, $statement) {
	$u = new Upgrade(NULL);
	$u->set('upg_major_version', 97);
	$u->set('upg_minor_version', 0);
	$u->set('upg_patch_version', $patch);
	$u->set('upg_name', "joinery-core-97.0.{$patch}.tar.gz");
	if ($statement !== null) { $u->set('upg_release_statement', $statement); }
	$u->prepare();
	$u->save();
	return $u;
}

// ---------------------------------------------------------------------------
section('Every logged statement is on record');

$row = ReleaseLogEntry::record('97.0.1', rle_doc(9001, '97.0.1'));
check($row->key > 0 && (int)$row->get('rle_log_index') === 9001 && $row->get('rle_log_origin') === 'log.example.test', 'recorded with its origin and index');
check(ReleaseLogEntry::versionLogged('97.0.1') && !ReleaseLogEntry::versionLogged('97.0.2'), 'a logged version is spent; another is not');
$refused = false;
try { ReleaseLogEntry::record('97.0.3', '{"envelope":{}}'); } catch (Exception $e) { $refused = true; }
check($refused, 'a statement without its log entry cannot be recorded');

// ---------------------------------------------------------------------------
section('The number the next release takes, for the publisher and its form alike');

$number = function (...$args) { $n = ReleaseNumber::next(...$args); return $n['major'] . '.' . $n['minor'] . '.' . $n['patch']; };
$n = ReleaseNumber::next(null, null, null, '97.0.40');
check($number(null, null, null, '97.0.40') === '97.0.40' && count($n['notes']) === 1 && strpos($n['notes'][0], '97.0.40') !== false,
	'a version prepared and never published is offered again, and why is said', json_encode($n));
$published = rle_row(40, null);
$n = ReleaseNumber::next(null, null, null, '97.0.40');
check($number(null, null, null, '97.0.40') === '97.0.41' && $n['notes'] === array(), 'once it has its row, the next one, with nothing to say', json_encode($n));
ReleaseLogEntry::record('97.0.41', rle_doc(9041, '97.0.41'));
$n = ReleaseNumber::next(null, null, null, '97.0.40');
check($number(null, null, null, '97.0.40') === '97.0.42' && count($n['notes']) === 1 && strpos($n['notes'][0], '97.0.41') === 0,
	'a number logged by a publish that did not finish is passed over, and named', json_encode($n));
check($number(98, 1, null, '97.0.40') === '98.1.41' && $number(98, 1, 7, '97.0.40') === '98.1.7', 'a part that is given stands');
$published->permanent_delete();
$db->exec("DELETE FROM rle_release_log_entries WHERE rle_version = '97.0.41'");
$form = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/views/admin/publish_upgrade.php'));
$publisher = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/includes/publish_upgrade.php'));
check(substr_count($form, 'ReleaseNumber::next(') === 1 && substr_count($publisher, 'ReleaseNumber::next(') === 1
	&& strpos($form . $publisher, 'nextReleasePatch(') === false, 'the form and the publisher both ask here, and neither works it out itself');

// ---------------------------------------------------------------------------
section('What nodes hold, and half-finished publishes');

$own = (int)$db->query("SELECT count(*) FROM upg_upgrades WHERE upg_release_statement <> ''")->fetchColumn();
if ($own === 0) {
	rle_row(1, null);
	check(ReleaseStatementPublisher::unfinished() === array() && ReleaseStatementPublisher::previous($bare) === null,
		'before any release is logged: genesis, and nothing is unfinished');
	rle_row(2, rle_doc(9002, '97.0.2'));
	check(json_decode(base64_decode(ReleaseStatementPublisher::previous($bare)['envelope']['payload']), true)['version'] === '97.0.2',
		'previous() is the newest row holding a statement');
	rle_row(3, null);
	check(ReleaseStatementPublisher::unfinished() === array('97.0.3'), 'a later row with no statement is named as unfinished');
	rle_row(4, rle_doc(9004, '97.0.4'));
	check(ReleaseStatementPublisher::unfinished() === array(), 'and a logged row after it ends the question');

	// -----------------------------------------------------------------------
	section('The newest row counts only when it is one this site signed');

	$log = fake_release_log('log.example.test');
	$key = function () {
		openssl_pkey_export(openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1')), $pem);
		return array('pem' => $pem, 'b64' => base64_encode(ReleaseLogClient::publicDer($pem)));
	};
	$pair = sodium_crypto_sign_keypair();
	$release = array('secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_crypto_sign_publickey($pair));
	$release['b64'] = base64_encode($release['public']);
	$ours = $key();
	$theirs = $key();
	$keys = function (array $statement_keys) use ($release, $log) {
		return array('release_keys' => array($release['b64']), 'statement_keys' => array_column($statement_keys, 'b64'),
			'log_keys' => array(array('origin' => $log['origin'], 'key' => base64_encode($log['der']))));
	};
	$doc = function ($version, array $installed, array $signer, ?array $previous = null) use ($log) {
		return ReleaseStatementPublisher::log($log['client'], $log['shard'], ReleaseStatementPublisher::payload(array('version' => $version,
			'core_commit' => str_repeat('1', 40), 'agent_commit' => str_repeat('2', 40), 'go_toolchain' => 'go1.22.2', 'compressors' => array('gzip' => 'gzip'),
			'artifacts' => array('core' => str_repeat('c', 64)), 'keys_installed' => $installed)), $signer['pem'], $previous);
	};
	// The site: root's record of its keys, and the log's key as the repository lists it.
	$site = harness_scratch_dir('rle_site');
	mkdir($site . '/config', 0755, true);
	mkdir($site . '/' . ReleaseLogClient::KEYS_DIR . '/log', 0755, true);
	file_put_contents($site . '/' . ReleaseLogClient::KEYS_DIR . '/log/' . $log['origin'] . '.pub', base64_encode($log['der']) . "\n");
	PackageSignature::persistProvenKeys(array('trust' => $keys(array($ours)) + array('set_by' => '97.0.10')), $site);

	$stored = function ($bytes) use ($db) {
		$u = $db->prepare('UPDATE upg_upgrades SET upg_release_statement = ? WHERE upg_major_version = 97 AND upg_patch_version = 10');
		$u->execute(array($bytes));
	};
	$read = function () use ($site) {
		try { return ReleaseStatementPublisher::payloadOf(ReleaseStatementPublisher::previous($site))['version']; } catch (Exception $e) { return 'refused: ' . $e->getMessage(); }
	};
	// A set of fixes, as far as the moment its number is spent: nothing is logged here.
	$spent = 0;
	$issue = function () use ($site, $release, &$spent) {
		$spent = 0;
		return PackageFixChannel::issue($site, array(), array(), true, array('save' => false, 'state' => array('serial' => 4), 'release' => '97.0.10',
			'test_sites' => array(), 'keys' => $release, 'record' => function () {}, 'keys_file' => $site . '/config/release_verify_keys',
			'spend' => function () use (&$spent) { $spent++; throw new Exception('stopped here by the test'); }));
	};

	$first = $doc('97.0.9', $keys(array($ours)), $ours);
	$honest = $doc('97.0.10', $keys(array($ours)), $ours, json_decode($first, true));
	rle_row(10, $honest);
	check($read() === '97.0.10', 'our own release', $read());
	$r = $issue();
	check($spent === 1 && strpos($r['message'], 'stopped here by the test') !== false, 'a set of fixes stands on it', $r['message']);

	$stored($doc('97.0.10', $keys(array($ours, $theirs)), $theirs));
	check(strpos($read(), 'is not one this site signed') !== false, 'a row signed with another key is refused', $read());
	$r = $issue();
	check($r['status'] === 'failed' && $spent === 0 && strpos($r['message'], 'is not one this site signed') !== false,
		'and no set of fixes stands on it: no number spent, nothing logged', $r['message']);

	$other = json_decode($honest, true);
	$payload = json_decode(base64_decode($other['envelope']['payload']), true);
	$payload['keys_installed']['statement_keys'][] = $theirs['b64'];
	$other['envelope']['payload'] = base64_encode(json_encode($payload));
	$stored(json_encode($other));
	check(strpos($read(), 'is not one this site signed') !== false, 'our release with a key added to its list is refused', $read());

	$other = json_decode($honest, true);
	$other['key_chain'] = json_decode($doc('97.0.11', $keys(array($theirs)), $theirs, json_decode($doc('97.0.8', $keys(array($theirs)), $theirs), true)), true)['key_chain'];
	$stored(json_encode($other));
	check(strpos($read(), 'is not one this site signed') !== false, 'our release with another key chain beside it is refused', $read());

	// A change of keys: a release we signed installs a set root has not recorded here yet.
	$stored($doc('97.0.10', $keys(array($ours, $theirs)), $ours, json_decode($first, true)));
	check($read() === '97.0.10', 'a release of ours that changes the keys is ours: the next publish may follow it', $read());
	$r = $issue();
	check($r['status'] === 'failed' && $spent === 0 && strpos($r['message'], 'are not the ones root recorded') !== false,
		'but no set of fixes carries the change out before root has recorded it', $r['message']);
	PackageSignature::persistProvenKeys(array('trust' => $keys(array($ours, $theirs)) + array('set_by' => '97.0.10')), $site);
	$r = $issue();
	check($spent === 1, 'recorded, as a publish by root does: a set stands on it', $r['message']);
	// The next release is signed with the new key, and the repository may list that one alone by then.
	$stored($doc('97.0.10', $keys(array($theirs)), $theirs, json_decode($doc('97.0.9', $keys(array($ours, $theirs)), $ours, json_decode($first, true)), true)));
	check($read() === '97.0.10', 'the release that drops the old key, before root records it, is ours too', $read());
	$stored($doc('97.0.10', $keys(array($ours, $theirs)), $ours, json_decode($first, true)));
	check($read() === '97.0.10', 'and so is the one before it, signed with the old key, while the record holds both', $read());

	unlink($site . '/config/release_trust');
	$r = $issue();
	check($r['status'] === 'failed' && $spent === 0 && strpos($r['message'], 'Publish a release once as root') !== false, 'no record of root\'s: no set of fixes', $r['message']);
	check($read() === '97.0.10', 'a publish, which writes the first record, goes on', $read());
	file_put_contents($site . '/config/release_trust', '{}');
	check(strpos($read(), 'is not readable as root\'s record') !== false, 'a record that is there and not readable as one is not "none"', $read());
} else {
	check(true, 'this test database already holds logged releases; the ordering checks need an empty upg_upgrades');
}

$db->exec("DELETE FROM rle_release_log_entries WHERE rle_version LIKE '97.%'");
$db->exec("DELETE FROM upg_upgrades WHERE upg_major_version = 97");
harness_finish();
