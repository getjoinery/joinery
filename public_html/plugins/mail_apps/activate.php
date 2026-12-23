<?php
/**
 * Activation hook for mail_apps (PluginManager::activate() runs it inside its
 * transaction, before the plugin is recorded as on).
 *
 * With mail apps remembered as on (mail_apps_put_back, deactivate.php), the
 * hourly upkeep is made due at once: KeepMailAppsReachable turns them on again
 * at the next scheduled pass, within a minute or so, and not up to an hour
 * later. Nothing is asked of the server here: until the activation has
 * committed, no other process can load this plugin's classes.
 *
 * @version 1.0.0
 */

function mail_apps_activate() {
	if ((string)Globalvars::get_instance()->get_setting('mail_apps_put_back') === '') {
		return;
	}
	$upkeep = (new MultiScheduledTask(array('task_class' => 'KeepMailAppsReachable', 'plugin_name' => 'mail_apps', 'deleted' => false)))->first();
	if ($upkeep) {
		$upkeep->set('sct_last_run_time', null);
		$upkeep->save();
	}
}
?>
