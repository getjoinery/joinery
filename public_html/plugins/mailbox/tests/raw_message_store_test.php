<?php
/** @joinery-test
 * name: raw_message_store
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * RawMessageStore tests — the mail StorageProfile's key scheme + request-time I/O.
 *
 *  - keyFor() lays out mailbox/{yyyy}/{mm}/{id}.eml sharded by received-month.
 *  - LOCAL round-trip: write() lands a file under {site_root}/storage/ and read()
 *    returns identical bytes; itemsForRow()/reverseItemsForRow() enumerate the one
 *    .eml; a missing file makes itemsForRow() null and read() throw cleanly.
 *  - CLOUD round-trip via a mock driver (injected into the factory cache):
 *    read('cloud') pulls + returns bytes; delete('cloud') removes the object.
 *  - remove() takes every copy or throws; isGone() says so only of a copy that
 *    certainly is (B432, B433).
 *  - delete() is a no-op for inline / remote (nothing platform-owned).
 *
 * Run: php plugins/mailbox/tests/raw_message_store_test.php  (schema synced).
 *
 * @version 1.5 - a copy written again is not written over the old one; delete() takes the message
 * @version 1.4 - a backup object says since when it is what it is
 * @version 1.3 - remove() and isGone()
 * @version 1.2 - the file store is a target row: read()/delete() take the row's descriptor, a cloud raw is
 *                read from the store and key it records, and offloaded mail is a backup object
 *                (specs/storage_targets.md WP6)
 * @version 1.1 - one store: the mock is injected into the factory's single cache
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_domains_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_aliases_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/data/inbound_email_messages_class.php'));
require_once(PathHelper::getIncludePath('plugins/mailbox/includes/RawMessageStore.php'));
require_once(__DIR__ . '/../../../tests/lib/cloud_fixtures.php'); // InMemoryBlobDriver
require_once(__DIR__ . '/lib/mailbox_test_fixture.php'); // mailbox_purge_domains()

class RawMessageStoreTest {
	private $db;
	private $suffix;
	private $domain_id;
	private $alias_id;
	private $message_id;
	private $written_paths = array();

	function __construct() { $this->db = DbConnector::get_instance()->get_db_link(); }

	private function out($m) { echo (php_sapi_name() === 'cli' ? '' : '<br>') . $m . "\n"; }
	private function ok($c, $l) { return check((bool)$c, $l); }

	function run() {
		try {
			$this->setUp();
			$this->testKeyLayout();
			$this->testLocalRoundTrip();
			$this->testProfileEnumeration();
			$this->testMissingObject();
			$this->testCloudRoundTrip();
			$this->testRemoveAndGone();
			$this->testDeleteNoOps();
		} catch (\Throwable $e) {
			check(false, 'uncaught exception', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
		} finally {
			$this->tearDown();
		}
	}

	private function setUp() {
		$this->preClean();
		$this->suffix = substr(md5(uniqid('rms', true)), 0, 8);

		$domain = new InboundEmailDomain(NULL);
		$domain->set('ied_domain', 'rms-test-' . $this->suffix . '.example');
		$domain->set('ied_is_enabled', true);
		$domain->save();
		$this->domain_id = intval($domain->key);

		$a = new InboundEmailAlias(NULL);
		$a->set('iea_ied_inbound_email_domain_id', $this->domain_id);
		$a->set('iea_alias', 'box' . $this->suffix);
		$a->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
		$a->set('iea_is_enabled', true);
		$a->prepare(); $a->save();
		$this->alias_id = intval($a->key);

		// A stored message with a fixed received-month, so the key layout is exact.
		$stmt = $this->db->prepare("INSERT INTO iem_inbound_email_messages
			(iem_ied_inbound_email_domain_id, iem_iea_inbound_email_alias_id, iem_sender, iem_recipient,
			 iem_subject, iem_message_id_header, iem_received_time)
			VALUES (?, ?, 'from@x', ?, 'subj', ?, '2026-03-15 12:00:00')
			RETURNING iem_inbound_email_message_id");
		$stmt->execute(array($this->domain_id, $this->alias_id, 'box' . $this->suffix . '@x',
			'<rms-' . $this->suffix . '@x>'));
		$this->message_id = intval($stmt->fetchColumn());

		$this->out('  fixtures ready (suffix ' . $this->suffix . ', id ' . $this->message_id . ')');
	}

	private function preClean() {
		mailbox_purge_domains('rms-test-%');
	}

	private function testKeyLayout() {
		section('Key layout');
		$key = RawMessageStore::keyFor($this->message_id);
		$this->ok($key === 'mailbox/2026/03/' . $this->message_id . '.eml',
			'keyFor lays out mailbox/{yyyy}/{mm}/{id}.eml (' . $key . ')');
		$path = RawMessageStore::localPathForKey($key);
		$expected_base = rtrim(PathHelper::getSiteRoot(), '/') . '/storage/';
		$this->ok(strpos($path, $expected_base) === 0, 'local path is rooted at {site_root}/storage/');
	}

	private function testLocalRoundTrip() {
		section('Local round-trip');
		$raw = "From: a@b\r\nSubject: hi\r\n\r\nbody bytes " . $this->suffix;
		$descriptor = RawMessageStore::write($this->message_id, $raw);
		$this->ok($descriptor['driver'] === 'local', 'write() returns driver=local');
		$path = RawMessageStore::localPathForKey($descriptor['key']);
		$this->written_paths[] = $path;
		$this->ok(is_file($path), 'write() created the local .eml file');
		$this->ok(RawMessageStore::read(array('driver' => 'local', 'key' => $descriptor['key'])) === $raw, 'read(local) returns identical bytes');

		$reading = fopen($path, 'rb');
		RawMessageStore::write($this->message_id, 'another copy');
		$this->ok(file_get_contents($path) === 'another copy' && stream_get_contents($reading) === $raw, 'a copy written again takes the place of the old one, and is not written over it');
		fclose($reading);
		RawMessageStore::write($this->message_id, $raw);

		// Persist the descriptor so the profile enumeration reads the real key.
		$this->db->prepare("UPDATE iem_inbound_email_messages
			SET iem_raw_storage_driver='local', iem_raw_storage_key=?
			WHERE iem_inbound_email_message_id=?")->execute(array($descriptor['key'], $this->message_id));
	}

	private function testProfileEnumeration() {
		section('Profile enumeration');
		$profile = new RawMessageStore();
		$this->ok($profile->visibility() === 'private', 'profile visibility is private');
		$this->ok($profile->table() === 'iem_inbound_email_messages', 'profile targets the messages table');
		$this->ok($profile->rowExists($this->message_id), 'rowExists true for the fixture');
		$this->ok($profile->isEligibleRow($this->message_id), 'isEligibleRow true for a local row');

		$fwd = $profile->itemsForRow($this->message_id);
		$this->ok(is_array($fwd) && count($fwd) === 1, 'itemsForRow enumerates exactly one object');
		$this->ok($fwd[0]['content_type'] === 'message/rfc822', 'forward item is message/rfc822');
		$this->ok(substr($fwd[0]['name'], -4) === '.eml', 'forward name is the .eml key');
		$this->ok($profile->reverseItemsForRow($this->message_id) === array(), 'a local row has nothing to pull back');

		// Offloaded: the row records its store and full key, and the reverse
		// item reads that key back, with the relative name beside it.
		$this->db->prepare("UPDATE iem_inbound_email_messages SET iem_raw_storage_driver='cloud',
			iem_raw_bkt_backup_target_id=515151, iem_raw_remote_key=? WHERE iem_inbound_email_message_id=?")
			->execute(array('mail-site/' . $fwd[0]['name'], $this->message_id));
		$rev = $profile->reverseItemsForRow($this->message_id);
		$this->ok(count($rev) === 1 && $rev[0]['remote_key'] === 'mail-site/' . $fwd[0]['name'] && $rev[0]['name'] === $fwd[0]['name'],
			'reverseItemsForRow reads the recorded key, the same single object');

		$objects = array_values(array_filter($profile->backupObjects(), function ($o) { return $o['id'] === $this->message_id; }));
		$this->ok(count($objects) === 1 && $objects[0]['name'] === 'mailbox/' . $this->message_id . '.eml'
			&& $objects[0]['target_id'] === 515151 && $objects[0]['remote_key'] === 'mail-site/' . $fwd[0]['name'],
			'offloaded mail is a backup object, named so no stored file name can be it', json_encode($objects));
		$this->ok($profile->backupObject($this->message_id) == $objects[0], 'backupObject() describes the one row the same way');

		// A lowering puts the opened copy under the same name (B526).
		$as = function (string $offloaded, bool $sealed) use ($profile) {
			$this->db->prepare("UPDATE iem_inbound_email_messages SET iem_raw_sync_last_attempt=?, iem_raw_sealed=?, iem_size_bytes=900
				WHERE iem_inbound_email_message_id=?")->execute(array($offloaded, $sealed ? 'true' : 'false', $this->message_id));
			return $profile->backupObject($this->message_id);
		};
		$sealed = $as('2026-12-01 10:00:00', true);
		$held = array('epoch' => 'e', 'object_bytes' => BackupObjects::stored_bytes(1300), 'object_sha256' => 'x');
		$this->ok(BackupObjects::is_current($held, $sealed) && BackupObjects::is_current($held + array('as_of' => '2026-12-01 10:00:01'), $sealed),
			'a sealed raw is what the backup holds of it', json_encode($sealed));
		$opened = $as('2026-12-02 10:00:00', false);
		$this->ok(!BackupObjects::is_current($held, $opened) && !BackupObjects::is_current($held + array('as_of' => '2026-12-01 10:00:01'), $opened),
			'opened and offloaded again it is not, whether the record names a time or not', json_encode($opened));
		$this->db->prepare("UPDATE iem_inbound_email_messages SET iem_raw_sync_last_attempt=NULL, iem_raw_sealed=false WHERE iem_inbound_email_message_id=?")
			->execute(array($this->message_id));
		$row = $profile->backupRow('mailbox/' . $this->message_id . '.eml');
		$this->ok($row !== null && $row['driver'] === 'cloud' && $row['placement'] === RawMessageStore::localPathForKey($fwd[0]['name']),
			'a restore finds the message by its object name, and where its raw goes', json_encode($row));
		$this->ok($profile->backupRow('photo.png') === null && $profile->backupRow('mailbox/x.eml') === null, 'a name that is not mail is not its');

		$this->db->prepare("UPDATE iem_inbound_email_messages SET iem_raw_storage_driver='local',
			iem_raw_bkt_backup_target_id=NULL, iem_raw_remote_key=NULL WHERE iem_inbound_email_message_id=?")
			->execute(array($this->message_id));
	}

	private function testMissingObject() {
		section('Missing object');
		$profile = new RawMessageStore();
		// Point the row at a key whose file does not exist.
		$this->db->prepare("UPDATE iem_inbound_email_messages
			SET iem_raw_storage_key=? WHERE iem_inbound_email_message_id=?")
			->execute(array('mailbox/2026/03/does-not-exist.eml', $this->message_id));
		$this->ok($profile->itemsForRow($this->message_id) === null, 'itemsForRow null when the file is missing');

		$threw = false;
		try { RawMessageStore::read(array('driver' => 'local', 'key' => 'mailbox/2026/03/missing.eml')); }
		catch (RawMessageStoreException $e) { $threw = true; }
		$this->ok($threw, 'read(local) throws cleanly on a missing file');

		// Restore the real key for later steps.
		$key = RawMessageStore::keyFor($this->message_id);
		$this->db->prepare("UPDATE iem_inbound_email_messages
			SET iem_raw_storage_key=? WHERE iem_inbound_email_message_id=?")
			->execute(array($key, $this->message_id));
	}

	private function testCloudRoundTrip() {
		section('Cloud round-trip');
		$mock = new InMemoryBlobDriver();
		$key = RawMessageStore::keyFor($this->message_id);
		$raw = "From: c@d\r\nSubject: cloud\r\n\r\ncloud bytes " . $this->suffix;
		$mock->objects['mail-site/' . $key] = $raw;
		CloudStorageDriverFactory::$test_drivers[515151] = $mock;
		$descriptor = array('driver' => 'cloud', 'key' => $key, 'target_id' => 515151, 'remote_key' => 'mail-site/' . $key);

		$this->ok(RawMessageStore::read($descriptor) === $raw, 'read(cloud) pulls identical bytes from the store and key the row records');
		$threw = false;
		try { RawMessageStore::read(array('target_id' => 999999998) + $descriptor); }
		catch (RawMessageStoreException $e) { $threw = true; }
		$this->ok($threw, 'a store this site has no driver for is a clean refusal');

		RawMessageStore::delete($descriptor, 0);
		$this->ok(!array_key_exists('mail-site/' . $key, $mock->objects), 'delete(cloud) removes the private object');

		$this->resetFactory();
	}

	private function testRemoveAndGone() {
		section('One at a time on a message\'s raw copy');
		$rival = (new ReflectionMethod('DbConnector', 'connect'))->invoke(null, '');
		$raw_lock = '(' . CloudOffloadEngine::lockSpace(RawMessageStore::TABLE) . ', 990077)';
		$others_may = function () use ($rival, $raw_lock) {
			$got = (bool)$rival->query('SELECT pg_try_advisory_lock' . $raw_lock)->fetchColumn();
			if ($got) { $rival->query('SELECT pg_advisory_unlock' . $raw_lock); }
			return $got;
		};
		check(RawMessageStore::holding(990077, $others_may) === false && $others_may(), 'while one is written or removed nobody else has its row, and afterwards they may');

		section('Removed whole, or not at all; gone, or only out of reach');
		$removes = function (array $raw) {
			try { RawMessageStore::remove($raw); return ''; } catch (RawMessageStoreException $e) { return $e->getMessage(); }
		};
		$store = new InMemoryBlobDriver();
		CloudStorageDriverFactory::$test_drivers[515151] = $store;
		$key = RawMessageStore::write($this->message_id, 'raw bytes')['key'];
		$path = RawMessageStore::localPathForKey($key);
		$this->written_paths[] = $path;
		$local = array('driver' => 'local', 'key' => $key);
		$cloud = array('driver' => 'cloud', 'key' => $key, 'target_id' => 515151, 'remote_key' => 'mail-site/' . $key);
		$store->objects[$cloud['remote_key']] = 'raw bytes';

		// Local.
		$this->ok(!RawMessageStore::isGone($local), 'a file that is there is not gone');
		$this->ok($removes($local) === '' && !is_file($path) && RawMessageStore::isGone($local), 'removed, it is');
		$this->ok($removes($local) === '', 'removing it again is no failure');
		$away = array('driver' => 'local', 'key' => 'mailbox/1998/01/' . $this->message_id . '.eml');
		$this->ok(!RawMessageStore::isGone($away) && $removes($away) !== '', 'a file whose whole folder is missing is neither gone nor removed');

		// In the file store.
		$this->ok(!RawMessageStore::isGone($cloud), 'an object that is there is not gone');
		$store->refuse_delete_keys = array($cloud['remote_key']);
		$this->ok($removes($cloud) !== '' && isset($store->objects[$cloud['remote_key']]), 'a delete the store refuses is a removal that failed');
		$store->refuse_delete_keys = array();
		RawMessageStore::write($this->message_id, 'raw bytes');
		$held = $store->objects;
		$store->objects = array();
		$this->ok(!RawMessageStore::isGone($cloud) && RawMessageStore::read($cloud) === 'raw bytes',
			'an object gone while its local copy waits for the backups is not gone, and that copy is read');
		$store->objects = $held;
		$this->ok($removes($cloud) === '' && !$store->objects && !is_file($path), 'removed, the object and that local copy both go');
		$this->ok(RawMessageStore::isGone($cloud), 'and it is gone');
		$store->answers = false;
		$this->ok(!RawMessageStore::isGone($cloud), 'not when the store no longer answers for its bucket');
		$this->ok(!RawMessageStore::isGone(array('target_id' => 999999998) + $cloud) && $removes(array('target_id' => 999999998) + $cloud) !== '',
			'nor in a store this site has no driver for, which removes nothing');
		$this->ok(!RawMessageStore::isGone(array('driver' => 'remote', 'key' => '')) && $removes(array('driver' => 'inline', 'key' => '')) === '',
			'a message with no stored copy has none to lose or remove');
		$this->resetFactory();
	}

	private function testDeleteNoOps() {
		section('Delete no-ops');
		// inline / remote own no platform object — delete must not throw or touch fs.
		$threw = false;
		try {
			RawMessageStore::delete(array('driver' => 'inline', 'key' => ''), 0);
			RawMessageStore::delete(array('driver' => 'remote', 'key' => 'inbound_email/whatever.eml'), 0);
		} catch (\Throwable $e) { $threw = true; }
		$this->ok(!$threw, 'delete() is a silent no-op for inline and remote');
	}

	private function resetFactory() {
		CloudStorageDriverFactory::$test_drivers = array();
		CloudStorageDriverFactory::reset();
	}

	private function tearDown() {
		$this->resetFactory();
		foreach ($this->written_paths as $p) { if (is_file($p)) @unlink($p); }
		try {
			if ($this->domain_id) {
				$this->db->exec("DELETE FROM iem_inbound_email_messages WHERE iem_ied_inbound_email_domain_id = " . intval($this->domain_id));
				$this->db->exec("DELETE FROM iea_inbound_email_aliases WHERE iea_ied_inbound_email_domain_id = " . intval($this->domain_id));
				$this->db->exec("DELETE FROM ied_inbound_email_domains WHERE ied_inbound_email_domain_id = " . intval($this->domain_id));
			}
		} catch (\Throwable $e) {}
	}
}

$test = new RawMessageStoreTest();
$test->run();
harness_finish();
