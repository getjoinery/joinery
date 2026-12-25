<?php
/** @joinery-test
 * name: content_version_history
 * tier: test-db
 * env: any
 * needs: []
 * covers: [public_html/data/*_class.php, public_html/plugins/**data/*_class.php, public_html/adm/admin_email_template_edit.php]
 */
/**
 * A saved version is the content as it was before the save.
 *
 * The edit pages offer "Load another version" to bring back earlier content,
 * so each save records what it is about to replace. Recording the new content
 * instead made every listed version the current one, and the content a
 * record was created with was never kept at all. A record not saved yet has
 * no versions.
 *
 * Run: php tests/unit/content_version_history_test.php
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$suffix = substr(md5((string)microtime(true)), 0, 6);

$latest_version = function ($type, $id) {
	$versions = new MultiContentVersion(array('type' => $type, 'foreign_key_id' => $id),
		array('content_version_id' => 'DESC'), 1);
	foreach ($versions as $v) {
		return $v;
	}
	return null;
};

section('An edit records the content it replaces');

$template = new EmailTemplate(NULL);
$template->set('emt_name', 'Harness template v1 ' . $suffix);
$template->set('emt_body', 'body v1');
$template->set('emt_subject', 'subject v1');
$template->set('emt_type', 1);
$template->save();
harness_register_model('EmailTemplate', (int)$template->key);
check($latest_version(ContentVersion::TYPE_EMAIL_TEMPLATE, $template->key) === null,
	'creating a record records no version (the record itself holds v1)');

$template = new EmailTemplate($template->key, TRUE);
$template->set('emt_name', 'Harness template v2 ' . $suffix);
$template->set('emt_body', 'body v2');
$template->set('emt_subject', 'subject v2');
$template->save();
$v = $latest_version(ContentVersion::TYPE_EMAIL_TEMPLATE, $template->key);
check($v !== null && $v->get('cvn_content') === 'body v1', 'the version holds the body before the save',
	$v ? (string)$v->get('cvn_content') : 'no version');
check($v !== null && $v->get('cvn_title') === 'Harness template v1 ' . $suffix, 'and the name before the save',
	$v ? (string)$v->get('cvn_title') : 'no version');
check($v !== null && $v->get('cvn_subject') === 'subject v1', 'and the subject before the save',
	$v ? json_encode($v->get('cvn_subject')) : 'no version');
$template = new EmailTemplate($template->key, TRUE);
check($template->get('emt_body') === 'body v2', 'the record holds the new body');

// The edit page's own call, read from it: what it leaves out is not shown.
$shows = preg_match('/ContentVersion::show_in_record\([^;]*ContentVersion::TYPE_EMAIL_TEMPLATE, ([^)]*)\);/',
	(string)file_get_contents(PathHelper::getIncludePath('adm/admin_email_template_edit.php')), $m) ? $m[1] : '';
$columns = array_map(function ($c) { return trim($c, " '"); }, explode(',', $shows));
$form_of = function (?int $version) use ($template, $columns) {
	$shown = new EmailTemplate($template->key, TRUE);
	ContentVersion::show_in_record($version, $shown, ContentVersion::TYPE_EMAIL_TEMPLATE, ...$columns);
	return array($shown->get('emt_body'), $shown->get('emt_subject'));
};
check($form_of((int)$v->key) === array('body v1', 'subject v1'), 'the edit form shows an earlier version with the subject it had', json_encode($form_of((int)$v->key)));
SystemBase::server_initiated_write(function () use ($template) { ContentVersion::NewVersion(ContentVersion::TYPE_EMAIL_TEMPLATE, $template->key, 'body of old', 'n', 'n'); });
$old = $latest_version(ContentVersion::TYPE_EMAIL_TEMPLATE, $template->key);
check($form_of((int)$old->key) === array('body of old', 'subject v2'), 'a version that holds no subject leaves the one there is', json_encode($form_of((int)$old->key)));
$old->permanent_delete();

section('A record not saved yet has no versions');

$none = new MultiContentVersion(array('type' => ContentVersion::TYPE_EMAIL_TEMPLATE, 'foreign_key_id' => NULL));
check(count($none) === 0, 'no record id lists none, never every record\'s', 'count: ' . count($none));

section('A record deleted for good takes its versions along (B606)');

$versions_of = function ($type, $id): int { return (new MultiContentVersion(array('type' => $type, 'foreign_key_id' => $id)))->count_all(); };
$id = (int)$template->key;
SystemBase::server_initiated_write(function () use ($id) { ContentVersion::NewVersion(ContentVersion::TYPE_AGENT_FILE, $id, 'of another kind, with the same number'); });
$refused = '';
try {
	ContentVersion::delete_with(ContentVersion::TYPE_EMAIL_TEMPLATE, $id, function () { throw new SystemDisplayableError('not this one'); });
} catch (SystemDisplayableError $e) {
	$refused = $e->getMessage();
}
check($refused === 'not this one' && $versions_of(ContentVersion::TYPE_EMAIL_TEMPLATE, $id) === 1, 'a delete that is refused leaves them', $refused);
ob_start();
$template->permanent_delete(true);
ob_end_clean();
check(EmailTemplate::check_if_exists($id) && $versions_of(ContentVersion::TYPE_EMAIL_TEMPLATE, $id) === 1, 'and a delete that only shows what it would do');
$template->soft_delete();
check($versions_of(ContentVersion::TYPE_EMAIL_TEMPLATE, $id) >= 1, 'so does the trash');
$template->permanent_delete();
check(!EmailTemplate::check_if_exists($id) && $versions_of(ContentVersion::TYPE_EMAIL_TEMPLATE, $id) === 0, 'deleted for good, none is left',
	(string)$versions_of(ContentVersion::TYPE_EMAIL_TEMPLATE, $id));
check($versions_of(ContentVersion::TYPE_AGENT_FILE, $id) === 1, 'and another kind of record with the same number keeps its own');

$saving = $deleting = array();
foreach (array_merge(glob(PathHelper::getIncludePath('data') . '/*_class.php'), glob(PathHelper::getIncludePath('plugins') . '/*/data/*_class.php')) as $file) {
	$code = (string)file_get_contents($file);
	if (basename($file) === 'content_versions_class.php' || !preg_match_all('/ContentVersion::NewVersion\(\s*ContentVersion::(TYPE_\w+)/', $code, $m)) { continue; }
	foreach ($m[1] as $type) {
		$saving[] = $type;
		if (strpos($code, 'ContentVersion::delete_with(ContentVersion::' . $type . ',') !== false) { $deleting[] = $type; }
	}
}
check(count($saving) >= 8 && $saving === $deleting, 'every model that saves versions deletes them with the record', implode(', ', array_diff($saving, $deleting)));

section('The versions left by records deleted before');

$kept = new EmailTemplate(NULL);
$kept->set('emt_name', 'Harness template kept ' . $suffix);
$kept->set('emt_body', 'kept v1');
$kept->set('emt_type', 1);
$kept->save();
harness_register_model('EmailTemplate', (int)$kept->key);
$kept = new EmailTemplate($kept->key, TRUE);
$kept->set('emt_body', 'kept v2');
$kept->save();
$gone = (int)$kept->key + 1000000;
SystemBase::server_initiated_write(function () use ($gone) { ContentVersion::NewVersion(ContentVersion::TYPE_EMAIL_TEMPLATE, $gone, 'the text of a template that is gone'); });
require_once(PathHelper::getIncludePath('migrations/versions_of_deleted_records.php'));
ob_start();
versions_of_deleted_records();
$said = ob_get_clean();
check($versions_of(ContentVersion::TYPE_EMAIL_TEMPLATE, $gone) === 0 && $versions_of(ContentVersion::TYPE_EMAIL_TEMPLATE, $kept->key) === 1,
	'go, and those of a record that is still there stay', trim($said));

// A site without one of the plugins has no table of its records. Renamed inside
// a transaction, the test database's own is back as soon as it is taken back.
$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
$db->exec('ALTER TABLE IF EXISTS itm_items RENAME TO itm_items_away');
SystemBase::server_initiated_write(function () use ($gone) { ContentVersion::NewVersion(ContentVersion::TYPE_ITEM, $gone, 'an item'); });
$threw = '';
ob_start();
try { versions_of_deleted_records(); } catch (PDOException $e) { $threw = $e->getMessage(); }
ob_end_clean();
check($threw === '' && $versions_of(ContentVersion::TYPE_ITEM, $gone) === 1, 'a kind whose table is not on this site is left alone', $threw);
$db->rollBack();

harness_finish();
