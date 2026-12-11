<?php
/** @joinery-test
 * name: page_sql_writes
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/adm/**, public_html/views/**, public_html/logic/**, public_html/ajax/**, public_html/plugins/**]
 */
/**
 * A page that writes with its own SQL is checked by nothing but itself.
 *
 * A model's save asks the writer's level and refuses a page view. An UPDATE,
 * INSERT or DELETE a page or logic file writes by hand passes neither check,
 * so the file has to ask for itself. Every such file is listed here with how
 * it is guarded; a file not on the list fails, so a new hand-written write is
 * a decision someone made and not a line that slipped in.
 *
 * 'guarded' files are admin actions: each must refuse anything but a POST and
 * ask the row's own write level (assert_can_write). The others say why they
 * need neither.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$known = array(
	'plugins/joinery_ai/views/admin/stop_run.php'      => 'guarded',
	'adm/logic/admin_cloud_storage_logic.php'          => 'guarded',
	'adm/admin_errors_delete.php'                      => 'a POST only; error rows have no owner to ask about, and the admin gate asks level 9',
	'plugins/joinery_ai/logic/admin_edit_logic.php'    => 'a POST only, after the recipe\'s own save was checked',
	'logic/drive_key_grants_reseal_logic.php'          => 'an API action for a signed-in member, on that member\'s own grants',
	'logic/notification_mark_all_read_logic.php'       => 'an API action for a signed-in member, on that member\'s own notifications',
	'plugins/mail_apps/logic/mail_submit_logic.php'    => 'an API action behind a mail app credential (MailAppAction)',
	'plugins/mailbox/logic/admin_mailbox_domains_logic.php' => 'restores a domain\'s mailboxes after the domain\'s own undelete() was checked',
	'plugins/mailbox/logic/check_mail_logic.php'       => 'an API action for a signed-in mailbox viewer: a rate-limit stamp taken before one fetch',
);

$root = rtrim(PathHelper::getIncludePath(''), '/') . '/';
$dirs = array('adm', 'views', 'logic', 'ajax');
foreach (glob($root . 'plugins/*', GLOB_ONLYDIR) ?: array() as $plugin) {
	foreach (array('views', 'admin', 'logic', 'ajax') as $sub) {
		if (is_dir("$plugin/$sub")) {
			$dirs[] = substr("$plugin/$sub", strlen($root));
		}
	}
}
foreach (glob($root . 'theme/*', GLOB_ONLYDIR) ?: array() as $theme) {
	$dirs[] = substr($theme, strlen($root));
}

// A write statement inside a quoted string, whatever line it starts on.
$write = '/["\']\s*(UPDATE\s+[a-z_]+\s+SET|INSERT\s+INTO\s+[a-z_]+|DELETE\s+FROM\s+[a-z_]+)\b/';
$found = array();
foreach ($dirs as $dir) {
	$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $dir, FilesystemIterator::SKIP_DOTS));
	foreach ($walk as $file) {
		if ($file->getExtension() !== 'php' || strpos($file->getPathname(), '/tests/') !== false) {
			continue;
		}
		if (preg_match($write, (string)file_get_contents($file->getPathname()))) {
			$found[substr($file->getPathname(), strlen($root))] = true;
		}
	}
}

section('Every page or logic file that writes with its own SQL is listed');
check(count($found) > 0, 'the search finds hand-written writes at all', 'found none: the pattern has stopped matching');
foreach (array_keys($found) as $rel) {
	check(isset($known[$rel]), "$rel is on the list",
		'it writes with its own SQL: use the model, or add it here with how the write is guarded');
}
foreach (array_keys($known) as $rel) {
	check(isset($found[$rel]), "$rel still writes with its own SQL", 'it no longer does: take it off the list');
}

section('A guarded admin action is a POST and asks the row\'s write level');
foreach ($known as $rel => $how) {
	if ($how !== 'guarded' || !is_file($root . $rel)) {
		continue;
	}
	$src = (string)file_get_contents($root . $rel);
	check(strpos($src, "REQUEST_METHOD") !== false, "$rel refuses anything but a POST");
	check(strpos($src, '->assert_can_write($session)') !== false, "$rel asks assert_can_write() before its SQL");
}

harness_finish();
