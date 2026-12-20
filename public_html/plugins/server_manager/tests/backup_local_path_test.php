<?php
/** @joinery-test
 * name: backup_local_path
 * tier: safe
 * env: any
 * needs: []
 */
/**
 * The backup page names a file on the node by the path the node's own listing
 * gave. A node keeps a site's backups in /backups or in {site root}/backups.
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/backup_actions_logic.php'));

section('A file in a backups directory is taken');
foreach (array('/backups/a.sql.gz', '/var/www/html/site-1/backups/a b.tar.gz.enc') as $path) {
	check(backup_actions_is_local_backup($path), $path);
}
section('Anything else is refused');
foreach (array('', 'a.sql.gz', 'backups/a', '/backups/', '/backups/..', '/backups/.', '/backups/sub/a',
	'/var/www/../backups/a', '/var/www/html/site/uploads/a', '/etc/passwd', "/backups/a\nb", "/backups/a\n",
	'/var/$(id)/backups/a') as $path) {
	check(!backup_actions_is_local_backup($path), json_encode($path));
}
harness_finish();
