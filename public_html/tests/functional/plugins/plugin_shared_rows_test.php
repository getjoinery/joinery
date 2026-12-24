<?php
/** @joinery-test
 * name: plugin_shared_rows
 * tier: test-db
 * slow: true
 * alone: true
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/PluginSharedRows.php, public_html/includes/PluginInstallIdentity.php, public_html/includes/PluginManager.php, public_html/data/plugins_class.php, public_html/data/content_versions_class.php, public_html/data/entity_attachments_class.php, public_html/adm/admin_plugins.php]
 */
/**
 * What an uninstalled plugin's records leave in core's shared tables, and the
 * numbers the next install gives (spec plugin_uninstall_shared_rows). Against
 * a fixture plugin written under plugins/ for the run and removed after it,
 * whose kinds of record are its own (zsr_...):
 *   - uninstall clears the photos, saved versions, search texts, attachments
 *     (with their files), reactions and reports of the kinds its manifest
 *     declares; the photo's file, other kinds and other plugins' rows stay
 *   - what it would clear is counted before anything is deleted, and the run
 *     stops there when a row is not the test's own
 *   - no kind, a kind of core's and a kind another installed plugin declares
 *     (switched off) clear nothing; nor does anything when a plugin's
 *     manifest cannot be read
 *   - uninstall notes the highest number of every sequence, and the next
 *     install goes on above it, a migration's own row included
 *   - the note survives a second uninstall, a folder that is gone and an
 *     install that failed; with no note, numbers go on above what a shared
 *     table holds (the mail queue by the table's name)
 *   - a row that cannot be deleted leaves the uninstall finished and its
 *     table named on the plugin's row
 *   - the Plugins page says so in the question only when there is something
 *
 * Run:  php tests/functional/plugins/plugin_shared_rows_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../lib/harness.php');
require_once(__DIR__ . '/../../lib/test_plugins.php');
require_once(__DIR__ . '/../../lib/page.php');
harness_boot();
harness_hold_test_plugins();
harness_test_mode();

$manager = PluginManager::getInstance();
$db = DbConnector::get_instance()->get_db_link();
$queue_dir = (string)RootRequest::$queue_stand_in;

$NAME = 'zzsharedrows';
$OTHER = 'zzsharedother';
$TYPE = 990001;                       // zsr_thing's number among saved versions
$THINGS = 'zsr_things';
$SEQ = 'zsr_things_zsr_thing_id_seq';
$LONGER = 'zsr_things_archive';       // a longer-named table, whose sequence starts like zsr_things'
$LONGER_SEQ = 'zsr_things_archive_zsr_old_id_seq';
$MADE = 'zsr_made';                   // made by the migration, no class names it
$MADE_SEQ = 'zsr_made_id_seq';

// ---- the fixture plugins ---------------------------------------------------
$write_plugin = function (string $name, array $contracts, string $migration = '') use ($NAME, $THINGS, $LONGER) {
	$dir = PathHelper::getIncludePath('plugins/' . $name);
	harness_remove_tree($dir);
	mkdir($dir . '/data', 0755, true);
	file_put_contents($dir . '/plugin.json', json_encode(array('name' => 'Shared rows fixture ' . $name, 'version' => '1.0.0',
		'description' => 'Harness fixture; safe to delete', 'contracts' => (object)$contracts), JSON_PRETTY_PRINT));
	if ($name === $NAME) {
		foreach (array('ZsrThing' => array($THINGS, 'zsr_thing_id', 'things'), 'ZsrOldThing' => array($LONGER, 'zsr_old_id', 'old_things')) as $class => $t) {
			file_put_contents($dir . '/data/zsr_' . $t[2] . '_class.php', "<?php\n"
				. "class $class extends SystemBase {\n"
				. "\tpublic static \$prefix = 'zsr';\n"
				. "\tpublic static \$tablename = '{$t[0]}';\n"
				. "\tpublic static \$pkey_column = '{$t[1]}';\n"
				. "\tpublic static \$field_specifications = array(\n"
				. "\t\t'{$t[1]}' => array('type'=>'int8', 'is_nullable'=>false, 'serial'=>true),\n"
				. "\t\t'zsr_label' => array('type'=>'varchar(64)'),\n"
				. "\t\t'zsr_reaction' => array('type'=>'int8'),\n"
				. "\t);\n"
				. "}\n"
				. "class Multi$class extends SystemMultiBase {\n\tprotected static \$model_class = '$class';\n}\n");
		}
	}
	if ($migration !== '') {
		mkdir($dir . '/migrations', 0755, true);
		file_put_contents($dir . '/migrations/migrations.php', "<?php\nreturn array(array('id' => 'zsr_seed', 'version' => '1.0.0', 'up' => function (\$dbconnector) {\n"
			. "\t\$db = \$dbconnector->get_db_link();\n\t$migration\n}));\n");
	}
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $p) {
		@chmod($p->getPathname(), $p->isDir() ? 0755 : 0644);
	}
	@chmod($dir, 0755);
};
$photo = function (string $kind) { return array('type' => $kind, 'class' => 'ZsrThing'); };
$CONTRACTS = array(
	'entity_photo' => array($photo('zsr_thing'), $photo('zsr_shared')),
	'seo_entity' => array(array('type' => 'zsr_thing', 'class' => 'ZsrThing', 'multi' => 'MultiZsrThing', 'namespace' => 'zsr-things',
		'admin_edit_url' => '/plugins/zzsharedrows/admin/thing?id=')),
	'content_versions' => array(array('type' => 'zsr_thing')),
	'record_kinds' => array(array('type' => 'zsr_thing'), array('type' => 'zsr_shared')),
);
$OTHER_CONTRACTS = array('record_kinds' => array(array('type' => 'zsr_shared'), array('type' => 'zsr_other')));
$SEED = "\$db->exec(\"INSERT INTO $THINGS (zsr_label) VALUES ('seeded')\");\n"
	. "\t\$db->exec('CREATE TABLE $MADE (id bigserial PRIMARY KEY, label text)');\n\treturn true;";

$drop_queued = function () use ($queue_dir, $NAME, $OTHER) {
	foreach (glob($queue_dir . '/*.json') ?: array() as $f) {
		$r = json_decode((string)file_get_contents($f), true);
		if (is_array($r) && in_array($r['args']['name'] ?? '', array($NAME, $OTHER), true)) {
			@unlink($f);
		}
	}
};

// ---- rows in the shared tables ---------------------------------------------
$KINDS = array('zsr_thing', 'zsr_shared', 'zsr_other', 'zsr_undeclared', $THINGS);
$count_of = function (string $table, string $kind) use ($db, $TYPE) {
	$column = PluginSharedRows::CLEARED[$table]['kind'];
	$q = $db->prepare("SELECT COUNT(*) FROM $table WHERE $column = ?");
	$q->execute(array($table === 'cvn_content_versions' ? (string)$TYPE : $kind));
	return (int)$q->fetchColumn();
};
$row = function (string $class, array $fields) {
	$r = new $class(NULL);
	foreach ($fields as $k => $v) { $r->set($k, $v); }
	$r->save();
	return $r;
};
$file = function (string $what) use (&$person) {
	return File::createFromBytes('shared rows fixture ' . bin2hex(random_bytes(12)), 'zsr-' . $what . '.txt', 'text/plain', (int)$person->key, array('fil_private' => true));
};
/** One of everything for record $number of $kind; versions only for zsr_thing, the one kind with a number for them. */
$leave = function (string $kind, int $number) use ($row, $file, &$person, $TYPE) {
	$photo_file = $file('photo');
	$row('EntityPhoto', array('eph_entity_type' => $kind, 'eph_entity_id' => $number, 'eph_fil_file_id' => $photo_file->key));
	if ($kind === 'zsr_thing') {
		ContentVersion::NewVersion($TYPE, $number, 'An earlier text', 'first', 'Thing');
		ContentVersion::NewVersion($TYPE, $number, 'A later text', 'second', 'Thing');
	}
	$row('SeoPageMetadata', array('spm_path' => "/zsr-things/$kind-$number", 'spm_entity_type' => $kind, 'spm_entity_id' => $number, 'spm_title' => 'Old search text'));
	$attached = $file('attachment');
	$row('EntityAttachment', array('eat_entity_type' => $kind, 'eat_entity_id' => $number, 'eat_fil_file_id' => $attached->key,
		'eat_filename' => 'zsr-attachment.txt', 'eat_usr_user_id' => $person->key));
	$reaction = $row('Reaction', array('rct_usr_user_id' => $person->key, 'rct_entity_type' => $kind, 'rct_entity_id' => $number));
	$row('ContentReport', array('rpt_usr_user_id' => $person->key, 'rpt_entity_type' => $kind, 'rpt_entity_id' => $number, 'rpt_reason' => 'spam'));
	return array('photo_file' => (int)$photo_file->key, 'attached_file' => (int)$attached->key, 'reaction' => (int)$reaction->key);
};
$ALL = array('eph_entity_photos' => 1, 'spm_seo_page_metadata' => 1, 'cvn_content_versions' => 2, 'eat_entity_attachments' => 1, 'rct_reactions' => 1, 'rpt_content_reports' => 1);

$cleanup = function () use ($db, $NAME, $OTHER, $THINGS, $LONGER, $MADE, $KINDS, $TYPE, $drop_queued) {
	foreach (array($NAME, $OTHER) as $n) {
		harness_remove_tree(PathHelper::getIncludePath('plugins/' . $n));
	}
	$drop_queued();
	foreach (array('EntityPhoto' => 'eph_entity_type', 'SeoPageMetadata' => 'spm_entity_type', 'EntityAttachment' => 'eat_entity_type', 'Reaction' => 'rct_entity_type',
			'ContentReport' => 'rpt_entity_type', 'QueuedEmail' => 'equ_entity_type') as $class => $column) {
		$multi = 'Multi' . $class;
		foreach ($KINDS as $kind) {
			foreach (new $multi(array($column => $kind)) as $r) { $r->permanent_delete(); }
		}
	}
	foreach (new MultiContentVersion(array('type' => $TYPE)) as $v) { $v = new ContentVersion($v->key, TRUE); if ($v->key) { $v->permanent_delete(); } }
	$files = $db->query("SELECT fil_file_id FROM fil_files WHERE fil_title IN ('zsr-photo.txt', 'zsr-attachment.txt') OR fil_name LIKE 'zsr-%'")->fetchAll(PDO::FETCH_COLUMN);
	foreach ($files as $id) { $f = new File((int)$id, TRUE); if ($f->key) { $f->permanent_delete(); } }
	foreach (array($LONGER, $THINGS, $MADE) as $t) { $db->exec("DROP TABLE IF EXISTS $t CASCADE"); }
	foreach ($db->query("SELECT relname FROM pg_class WHERE relkind = 'S' AND relname LIKE 'zsr\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $s) { $db->exec("DROP SEQUENCE IF EXISTS $s CASCADE"); }
	$db->exec("DELETE FROM del_deletion_rules WHERE del_target_table = '$THINGS'");
	foreach (array($NAME, $OTHER) as $n) {
		$db->prepare('DELETE FROM pil_plugin_install_ledger WHERE pil_plugin = ?')->execute(array($n));
		$db->prepare('DELETE FROM plm_plugin_migrations WHERE plm_plugin_name = ?')->execute(array($n));
		$db->prepare('DELETE FROM plv_plugin_versions WHERE plv_plugin_name = ?')->execute(array($n));
		$db->prepare('DELETE FROM plg_plugins WHERE plg_name = ?')->execute(array($n));
	}
};
$cleanup();
harness_defer($cleanup);
$person = make_user('shared_rows');

$add = function () use ($db, $THINGS) {
	return (int)$db->query("INSERT INTO $THINGS (zsr_label) VALUES ('added') RETURNING zsr_thing_id")->fetchColumn();
};
$seeded = function () use ($db, $THINGS) {
	return (int)$db->query("SELECT zsr_thing_id FROM $THINGS WHERE zsr_label = 'seeded'")->fetchColumn();
};
$note = function () use ($NAME) {
	return json_decode((string)Plugin::get_by_plugin_name($NAME)->get('plg_last_ids'), true);
};
$exists = function (string $rel) use ($db) {
	$q = $db->prepare('SELECT to_regclass(?) IS NOT NULL');
	$q->execute(array($rel));
	return (bool)$q->fetchColumn();
};
$throws = function (callable $fn) {
	try { $fn(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: '(empty)'; }
};
$admin = make_user('shared_rows_admin', 10);
$question = function () use ($admin, $NAME) {
	list($html, , $err) = harness_page_in_child('', array('uri' => '/admin/admin_plugins', 'user' => $admin->key, 'level' => 10,
		'code' => 'DbConnector::get_instance()->set_test_mode(); ContentVersion::useTypeForTest("zsr_thing", 990001); require(PathHelper::getIncludePath("adm/admin_plugins.php"));'));
	foreach (preg_split('~(?=<tr\b)~', $html) as $tr) {
		if (strpos($tr, 'Shared rows fixture ' . $NAME) !== false && preg_match('~data-jy-confirm="(This will drop all[^"]*)"~', $tr, $m)) {
			return html_entity_decode($m[1], ENT_QUOTES);
		}
	}
	return '(no uninstall question) ' . substr($err, 0, 300);
};
$SENTENCE = 'Photos, earlier versions and search texts of its records are deleted too.';

ContentVersion::useTypeForTest('zsr_thing', $TYPE);

// ---------------------------------------------------------------------------
section('Install, and records of the plugin in every shared table');

$write_plugin($NAME, $CONTRACTS, $SEED);
$write_plugin($OTHER, $OTHER_CONTRACTS);
$manager->install($NAME, false);
$manager->install($OTHER, false);
$plugin = Plugin::get_by_plugin_name($NAME);
check($plugin->get('plg_status') === 'inactive' && !Plugin::get_by_plugin_name($OTHER)->is_active(), 'both fixtures install, and are off');
check($seeded() === 1, 'a first install starts at number 1');
check(strpos($question(), $SENTENCE) === false && strpos($question(), 'This will drop all') === 0,
	'the question before an uninstall says nothing of shared rows while there are none', $question());

$old = array($seeded(), $add(), $add(), $add());
$last = max($old);
$left = $leave('zsr_thing', $last);
$shared = $leave('zsr_shared', $last);
$others = $leave('zsr_other', $last);
$undeclared = $leave('zsr_undeclared', $last);
$db->exec("INSERT INTO $LONGER (zsr_label) SELECT 'old' FROM generate_series(1, 9)");
$db->exec("INSERT INTO $MADE (label) VALUES ('a'), ('b')");

// ---------------------------------------------------------------------------
section('What uninstall would clear, decided and counted before anything is deleted');

$manifest = $plugin->get_plugin_metadata();
$would = PluginSharedRows::count($NAME, $manifest);
ksort($would);
$expected = $ALL;
ksort($expected);
check($would === $expected, 'exactly the rows this test made for zsr_thing', json_encode($would));
if ($would !== $expected) {
	// A row that is not the test's own would go with them.
	harness_finish();
	exit(1);
}
check(!in_array('zsr_shared', array_merge(...array_values(PluginSharedRows::clearable($NAME, $manifest))), true),
	'a kind another installed plugin declares is not cleared, though that plugin is off');
check(PluginSharedRows::clearable($NAME, array()) === array() && PluginSharedRows::count($NAME, array('contracts' => array())) === array(),
	'a manifest that declares nothing clears nothing');
$empty = array_fill_keys(array_keys(PluginSharedRows::KIND_CONTRACTS), array(array('type' => '', 'key' => ''), array(), 'zsr_thing', array('type' => null), array('type' => '%')));
check(PluginSharedRows::clearable($NAME, array('contracts' => $empty)) === array(), 'nor does an empty, missing or malformed kind');
$core = array_map(function ($kind) { return array('type' => $kind, 'key' => $kind); }, PluginSharedRows::CORE_KINDS);
check(PluginSharedRows::clearable($NAME, array('contracts' => array_fill_keys(array_keys(PluginSharedRows::KIND_CONTRACTS), $core))) === array(),
	"nor does a manifest that names core's kinds");
$real = array();
foreach (new MultiPlugin(array()) as $p) {
	if (!$p->is_uninstalled() && !in_array($p->get('plg_name'), array($NAME, $OTHER), true)) {
		$real = array_merge($real, PluginSharedRows::kinds($p->get_plugin_metadata() ?? array()));
	}
}
check($real && PluginSharedRows::clearable($NAME, array('contracts' => array_fill_keys(array_keys(PluginSharedRows::KIND_CONTRACTS),
	array_map(function ($kind) { return array('type' => $kind, 'key' => $kind); }, $real)))) === array(),
	'nor one that names the kinds of the plugins installed here', implode(', ', array_unique($real)));
check($throws(function () { ContentVersion::delete_kind(''); }) !== '' && $throws(function () { ContentVersion::delete_kind('zsr_undeclared'); }) !== '',
	'saved versions of no kind, or an unknown one, are refused');

// Another plugin whose manifest cannot be read may hold any of the kinds.
$other_row = Plugin::get_by_plugin_name($OTHER);
$other_metadata = $other_row->get('plg_metadata');
file_put_contents(PathHelper::getIncludePath('plugins/' . $OTHER . '/plugin.json'), '{ not json');
Plugin::updateColumns((int)$other_row->key, array('plg_metadata' => null));
$why = $throws(function () use ($NAME, $manifest) { PluginSharedRows::clearable($NAME, $manifest); });
check(strpos($why, $OTHER) !== false, 'nothing is cleared while the manifest of another installed plugin cannot be read', $why);
$write_plugin($OTHER, $OTHER_CONTRACTS);
Plugin::updateColumns((int)$other_row->key, array('plg_metadata' => $other_metadata));

check(strpos($question(), $SENTENCE) !== false, 'the question before the uninstall says they go too', $question());

// ---------------------------------------------------------------------------
section('Uninstall clears what the records left');

$manager->uninstall($NAME);
$drop_queued();
$plugin = Plugin::get_by_plugin_name($NAME);
check($plugin->is_uninstalled() && !$plugin->get('plg_install_error'), 'the plugin is uninstalled, with no error', (string)$plugin->get('plg_install_error'));
foreach ($ALL as $table => $n) {
	check($count_of($table, 'zsr_thing') === 0, "$table holds none of its rows");
}
check(!File::check_if_exists($left['attached_file']), "the attachment's file is gone");
check((bool)File::check_if_exists($left['photo_file']), "the photo's file is still there");
foreach (array('zsr_shared' => $shared, 'zsr_other' => $others, 'zsr_undeclared' => $undeclared) as $kind => $made) {
	$kept = 0;
	foreach (array_keys($ALL) as $table) { $kept += $table === 'cvn_content_versions' ? 0 : $count_of($table, $kind); }
	check($kept === 5 && File::check_if_exists($made['attached_file']) && File::check_if_exists($made['photo_file']),
		"the rows of $kind with the same number, and their files, are untouched", (string)$kept);
}

// ---------------------------------------------------------------------------
section('The numbers it gave are noted');

$noted = $note();
check(($noted[$SEQ] ?? 0) === $last, 'its own table', json_encode($noted));
check(($noted[$LONGER_SEQ] ?? 0) === 9, "a longer-named table's sequence, under its own name");
check(($noted[$MADE_SEQ] ?? 0) === 2, 'and that of a table a migration made');
check(!$exists($THINGS) && !$exists($LONGER) && !$exists($MADE) && !$exists($SEQ), 'the tables and sequences are gone');
PluginInstallIdentity::noteNumbers($NAME, array(), array());
PluginInstallIdentity::noteNumbers($NAME, array('zsr_nowhere', 'not a; name'), array(''));
PluginInstallIdentity::noteNumbers('zznosuchplugin', array('plg_plugins'), array());
$db->exec('CREATE SEQUENCE ' . $SEQ);
$db->query("SELECT nextval('" . $SEQ . "')");
PluginInstallIdentity::noteNumbers($NAME, array(), array($SEQ));
check(($note()[$SEQ] ?? 0) === $last && $last > 1, 'a sequence that stands below its note does not lower it', json_encode($note()));
$db->exec('DROP SEQUENCE ' . $SEQ);
check($note() === $noted, 'and noting nothing, or a name that is no table, changes nothing');

// ---------------------------------------------------------------------------
section('A new install goes on above them');

$manager->install($NAME, false);
check($seeded() > $last, "the row its migration adds has a higher number than any old one", $seeded() . ' after ' . $last);
$first = $add();
check($first > $last, 'and so has the first new record, which the rows left of an undeclared kind do not name', (string)$first);
check((int)$db->query("INSERT INTO $LONGER (zsr_label) VALUES ('new') RETURNING zsr_old_id")->fetchColumn() === 10, 'the longer-named table goes on from its own note');
check((int)$db->query("INSERT INTO $MADE (label) VALUES ('new') RETURNING id")->fetchColumn() === 3, "and the migration's table from its");
check(Plugin::get_by_plugin_name($NAME)->get('plg_last_ids') === null, 'the note is cleared');
EntityAttachment::removeAllFor('zsr_undeclared', $last + 1);
check($count_of('eat_entity_attachments', 'zsr_undeclared') === 1, "deleting another record's attachments leaves this one's");
EntityAttachment::removeAllFor('zsr_undeclared', $last);
check($count_of('eat_entity_attachments', 'zsr_undeclared') === 0 && !File::check_if_exists($undeclared['attached_file']),
	"and one record's attachments go with their files");

// ---------------------------------------------------------------------------
section('Two uninstalls in a row, the second of an empty install whose folder is gone');

$last = $add();
$manager->uninstall($NAME);
check(($note()[$SEQ] ?? 0) === $last, 'the first notes the last number', json_encode($note()));
$write_plugin($NAME, $CONTRACTS);
$manager->install($NAME, false);
check((int)$db->query("SELECT COUNT(*) FROM $THINGS")->fetchColumn() === 0, 'the next install is empty');
harness_remove_tree(PathHelper::getIncludePath('plugins/' . $NAME));
$manager->uninstall($NAME);
check(!$exists($THINGS) && ($note()[$SEQ] ?? 0) === $last, 'uninstalled from its ledger, the number has not fallen back', json_encode($note()));
$manager->uninstall($NAME);
check(($note()[$SEQ] ?? 0) === $last, 'nor by an uninstall of nothing');

$write_plugin($NAME, $CONTRACTS, 'return false;');
$refused = $throws(function () use ($manager, $NAME) { $manager->install($NAME, false); });
check($refused !== '' && ($note()[$SEQ] ?? 0) === $last, 'an install that fails keeps the note', $refused);
$write_plugin($NAME, $CONTRACTS);
$manager->install($NAME, false);
check($add() === $last + 1, 'and the one that works goes on from it');
$drop_queued();

// ---------------------------------------------------------------------------
section('Rows brought in with numbers of their own');

$db->exec("INSERT INTO $THINGS (zsr_thing_id, zsr_label) VALUES (500, 'brought in')");
$manager->uninstall($NAME);
check(($note()[$SEQ] ?? 0) === 500, 'the note holds the highest of them, above the sequence', json_encode($note()));

// ---------------------------------------------------------------------------
section('No note: numbers go on above what the shared tables hold');

$row('QueuedEmail', array('equ_from' => 'zsr@example.com', 'equ_from_name' => 'Fixture', 'equ_to' => 'zsr@example.com', 'equ_to_name' => 'Fixture', 'equ_subject' => 'About thing 40', 'equ_body' => 'x',
	'equ_status' => QueuedEmail::SENT, 'equ_entity_type' => $THINGS, 'equ_entity_id' => 40, 'equ_once_key' => 'zsr'));
Plugin::updateColumns((int)Plugin::get_by_plugin_name($NAME)->key, array('plg_last_ids' => null));
$write_plugin($NAME, $CONTRACTS, $SEED);
$manager->install($NAME, false);
check($seeded() === 41, "with mail in the queue for the old record 40, the first new record is 41", (string)$seeded());
check((int)$db->query("INSERT INTO $LONGER (zsr_label) VALUES ('new') RETURNING zsr_old_id")->fetchColumn() === 41, 'the same number for every sequence of the plugin');

// ---------------------------------------------------------------------------
section('A row that cannot be deleted');

$number = $add();
$stuck = $leave('zsr_thing', $number);
$db->prepare("INSERT INTO del_deletion_rules (del_source_table, del_target_table, del_target_column, del_action, del_message) VALUES ('rct_reactions', ?, 'zsr_reaction', 'prevent', 'zsr rule')")
	->execute(array($THINGS));
$db->prepare("UPDATE $THINGS SET zsr_reaction = ? WHERE zsr_thing_id = ?")->execute(array($stuck['reaction'], $number));
check(PluginSharedRows::count($NAME, Plugin::get_by_plugin_name($NAME)->get_plugin_metadata()) == $ALL, 'again only the rows this test made would go');
$manager->uninstall($NAME);
$drop_queued();
$plugin = Plugin::get_by_plugin_name($NAME);
check($plugin->is_uninstalled() && !$exists($THINGS), 'the uninstall finishes');
check(strpos((string)$plugin->get('plg_install_error'), 'rct_reactions') !== false && strpos((string)$plugin->get('plg_install_error'), 'eph_entity_photos') === false,
	'and the row names the table, and only that one', (string)$plugin->get('plg_install_error'));
check($count_of('rct_reactions', 'zsr_thing') === 1 && $count_of('rpt_content_reports', 'zsr_thing') === 0 && $count_of('eph_entity_photos', 'zsr_thing') === 0,
	'the other tables are cleared');
$write_plugin($NAME, $CONTRACTS);
$manager->install($NAME, false);
check($add() > $number, 'and no new record has the number of the row that stayed');
check(!Plugin::get_by_plugin_name($NAME)->get('plg_install_error'), 'the next install clears the message');

harness_finish();
