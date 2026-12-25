<?php
/** @joinery-test
 * name: harness_crash_reclaim
 * tier: db
 * env: dev-only
 * needs: [site-data]
 * covers: [public_html/tests/lib/harness.php]
 */
/**
 * A test that crashes still lets go of the stored files its clean-up deleted.
 *
 * After a crash the harness cleans up from its shutdown report, which ends in
 * exit(): the shutdown functions registered after it never ran, FileBlob's
 * flush of the reclaims it held back among them. Each file the clean-up deleted
 * was left as a record and bytes at zero references (B669).
 *
 * Run: php tests/functional/files/harness_crash_reclaim_test.php
 */
require_once(__DIR__ . '/../../lib/harness.php');
harness_boot();

section('A crash after a fixture is made');
$child = harness_scratch_dir('harness_crash_reclaim') . '/crash_reclaim_child_test.php';
file_put_contents($child, "<?php\nrequire " . var_export(PathHelper::getSiteRoot() . '/public_html/tests/lib/harness.php', true) . ";\n"
	. "harness_boot(array('name' => 'crash_reclaim_child', 'tier' => 'db', 'env' => 'dev-only', 'needs' => array('site-data')));\n"
	. "\$owner = make_user('crashreclaim');\n"
	. "\$f = File::createFromBytes('crash-reclaim-' . bin2hex(random_bytes(12)), 'crash.txt', 'text/plain', \$owner->key,\n"
	. "\tarray('fil_private' => true, 'fil_source' => File::SOURCE_DRIVE));\n"
	. "fwrite(STDOUT, 'BLOB:' . (int)\$f->get('fil_fbb_file_blob_id') . \"\\n\");\n"
	// Deleted inside a transaction, as a model's own delete is: the blob's
	// reclaim waits for a flush.
	. "harness_defer(function () use (\$f) { DbConnector::transaction(function () use (\$f) { \$f->permanent_delete(); }); });\n"
	. "throw new RuntimeException('a crash after the fixture');\n");
$out = array();
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' 2>&1', $out, $rc);
$text = implode("\n", $out);
check($rc !== 0 && strpos($text, 'test crashed before harness_finish()') !== false, 'construction: the child crashes', substr($text, -400));
$blob_id = preg_match('/^BLOB:(\d+)$/m', $text, $m) ? (int)$m[1] : 0;
check($blob_id > 0, 'construction: it made a stored file', substr($text, 0, 300));

$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT fbb_reference_count FROM fbb_file_blobs WHERE fbb_file_blob_id = ?');
$q->execute(array($blob_id));
$left = $q->fetchColumn();
check($left === false, 'the clean-up deleted it, and its stored file is let go of',
	$left === false ? '' : 'its record is still there, at ' . (int)$left . ' references');

harness_finish();
