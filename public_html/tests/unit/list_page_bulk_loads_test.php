<?php
/** @joinery-test
 * name: list_page_bulk_loads
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * What a list page reads once for the whole page instead of once per row.
 *
 * A list that asks each row for its owner, its stored bytes or its newest
 * message runs a query per row. The model answers for a whole page in one:
 * a collection given a list of ids, File::prime_blobs(), and Message's
 * counts_by_conversation() and latest_by_conversation(). This pins that each
 * gives the per-row answer, and counts the statements each one runs.
 *
 * Run: php tests/unit/list_page_bulk_loads_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

/** Counts the statements run on the connection while it is the statement class. */
class BulkLoadCountingStatement extends PDOStatement {
	public static $run = 0;
	protected function __construct() {}
	public function execute(?array $params = null): bool {
		self::$run++;
		return parent::execute($params);
	}
}

/** How many statements $fn runs. */
function statements_run(callable $fn): int {
	$db = DbConnector::get_instance()->get_db_link();
	$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, array('BulkLoadCountingStatement', array()));
	BulkLoadCountingStatement::$run = 0;
	try {
		$fn();
	} finally {
		$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, array('PDOStatement'));
	}
	return BulkLoadCountingStatement::$run;
}

$files = array();
harness_defer(function () use (&$files) {
	foreach ($files as $file) {
		try { $file->permanent_delete(); } catch (\Throwable $e) { /* teardown */ }
	}
});

try {
	$ann = make_user('BulkAnn');
	$bob = make_user('BulkBob');
	$cat = make_user('BulkCat');

	section('A collection given a list of ids reads them in one query');
	$users = null;
	$ran = statements_run(function () use (&$users, $ann, $bob) {
		$users = new MultiUser(array('usr_user_id' => array((int)$ann->key, (int)$bob->key, 2147483600)));
		count($users);
	});
	check($ran === 1, "one statement reads them all ($ran)");
	check(count($users) === 2, 'the two that exist come back, the id nobody has does not');
	check($users->get_by_key($bob->key) !== null && $users->get_by_key(2147483600) === null, 'each is found by its id, the missing one is NULL');
	check(count(new MultiUser(array('usr_user_id' => array()))) === 0, 'an empty list matches nothing');

	section('Message counts and newest messages for a page of conversations');
	$busy = Conversation::create_conversation(array($ann->key, $bob->key), null);
	harness_register_model('Conversation', $busy->key);
	$quiet = Conversation::create_conversation(array($ann->key, $cat->key), null);
	harness_register_model('Conversation', $quiet->key);
	$empty = Conversation::create_conversation(array($bob->key, $cat->key), null);
	harness_register_model('Conversation', $empty->key);
	$busy->add_message($ann->key, 'first');
	$busy->add_message($bob->key, 'second');
	$removed = $busy->add_message($ann->key, 'third, then removed');
	$quiet_only = $quiet->add_message($cat->key, 'only one');
	// Sent times are set apart by hand: three inserts in one moment have no newest.
	$db = DbConnector::get_instance()->get_db_link();
	$busy_messages = array();
	foreach (new MultiMessage(array('conversation_id' => $busy->key), array('msg_message_id' => 'ASC')) as $i => $m) {
		$busy_messages[] = $m;
	}
	foreach ($busy_messages as $i => $m) {
		$db->prepare("UPDATE msg_messages SET msg_sent_time = now() - (? || ' minutes')::interval WHERE msg_message_id = ?")
			->execute(array(30 - 10 * $i, (int)$m->key));
	}
	$removed->soft_delete();

	$ids = array((int)$busy->key, (int)$quiet->key, (int)$empty->key);
	$counts = null;
	$latest = null;
	$ran = statements_run(function () use (&$counts, $ids) { $counts = Message::counts_by_conversation($ids); });
	check($ran === 1, "the counts of three conversations are one statement ($ran)");
	$ran = statements_run(function () use (&$latest, $ids) { $latest = Message::latest_by_conversation($ids); });
	check($ran === 2, "their newest messages are two statements ($ran)");
	check(($counts[(int)$busy->key] ?? null) === 2, 'a conversation counts its live messages, not the removed one');
	check(($counts[(int)$quiet->key] ?? null) === 1 && !isset($counts[(int)$empty->key]), 'one message counts one; a conversation with none is absent');
	check(isset($latest[(int)$busy->key]) && (int)$latest[(int)$busy->key]->key === (int)$busy_messages[1]->key,
		'the newest live message is the second, the removed third is passed over');
	check(isset($latest[(int)$quiet->key]) && (int)$latest[(int)$quiet->key]->key === (int)$quiet_only->key && !isset($latest[(int)$empty->key]),
		'each conversation gets its own newest; one with none is absent');
	foreach ($ids as $id) {
		$one = new MultiMessage(array('conversation_id' => $id, 'deleted' => false), array('msg_sent_time' => 'DESC'), 1);
		$per_row = count($one) ? (int)$one->get(0)->key : null;
		$bulk = isset($latest[$id]) ? (int)$latest[$id]->key : null;
		$per_row_count = (new MultiMessage(array('conversation_id' => $id, 'deleted' => false)))->count_all();
		check($per_row === $bulk && (int)$per_row_count === ($counts[$id] ?? 0), "conversation $id: the page-wide answer is the per-row answer");
	}
	$ran = statements_run(function () {
		check(Message::counts_by_conversation(array()) === array() && Message::latest_by_conversation(array()) === array(),
			'no conversations gives nothing');
	});
	check($ran === 0, "and asks nothing ($ran)");

	// Two messages sent in the same instant: the later one written is the newest, every time.
	$tied_a = $quiet->add_message($ann->key, 'tied, written first');
	$tied_b = $quiet->add_message($cat->key, 'tied, written second');
	$db->prepare("UPDATE msg_messages SET msg_sent_time = '2030-01-01 00:00:00' WHERE msg_message_id IN (?, ?)")
		->execute(array((int)$tied_a->key, (int)$tied_b->key));
	$tied = Message::latest_by_conversation(array((int)$quiet->key));
	check((int)$tied_b->key > (int)$tied_a->key && (int)$tied[(int)$quiet->key]->key === (int)$tied_b->key,
		'of two sent in the same instant, the higher id is the newest');

	section('The stored-bytes rows of a page of files');
	for ($i = 0; $i < 3; $i++) {
		$files[] = File::createFromBytes('bulk-load-' . $i . '-' . bin2hex(random_bytes(8)), 'bulk_' . bin2hex(random_bytes(4)) . '.txt',
			'text/plain', (int)$ann->key, array());
	}
	$file_ids = array();
	$expected = array();
	foreach ($files as $file) {
		$file_ids[] = (int)$file->key;
		$expected[(int)$file->key] = $file->size_bytes();
	}
	// Two more files with the same bytes share one stored-bytes row.
	$same_bytes = 'bulk-load-shared-' . bin2hex(random_bytes(8));
	for ($i = 0; $i < 2; $i++) {
		$files[] = File::createFromBytes($same_bytes, 'bulk_shared_' . bin2hex(random_bytes(4)) . '.txt', 'text/plain', (int)$ann->key, array());
		$file_ids[] = (int)end($files)->key;
		$expected[(int)end($files)->key] = end($files)->size_bytes();
	}
	check((int)$files[3]->get('fil_fbb_file_blob_id') === (int)$files[4]->get('fil_fbb_file_blob_id'),
		'two files with the same bytes point at one stored-bytes row');
	$page = new MultiFile(array('fil_file_id' => $file_ids));
	check(count($page) === 5, 'the five files load as a page');
	$ran = statements_run(function () use ($page) { File::prime_blobs($page); });
	check($ran === 1, "one statement reads the stored-bytes rows of all five ($ran)");
	$ran = statements_run(function () use ($page) {
		foreach ($page as $file) {
			$file->size_bytes();
		}
	});
	check($ran === 0, "and asking each file its size afterwards reads nothing ($ran)");
	$held = (new ReflectionClass('File'))->getProperty('_blob_cache');
	$held->setAccessible(true);
	$all_held = true;
	$sizes_match = true;
	foreach ($page as $file) {
		$blob = $held->getValue($file);
		$all_held = $all_held && $blob instanceof FileBlob && (int)$blob->key === (int)$file->get('fil_fbb_file_blob_id');
		$sizes_match = $sizes_match && $file->size_bytes() === $expected[(int)$file->key] && $expected[(int)$file->key] > 0;
	}
	check($all_held, 'every file holds its own stored-bytes row after one call, the two that share one included');
	check($sizes_match, 'and each reports the size it reported when read alone');
	File::prime_blobs(array());
	check(true, 'an empty page asks nothing and does not throw');

} catch (\Throwable $e) {
	check(false, 'no exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
