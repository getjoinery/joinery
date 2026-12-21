<?php
/**
 * Uninstall hook for mail_apps (PluginManager::uninstall() runs it before the
 * plugin's tables are dropped).
 *
 * A site in a container takes back its request, and its Docker host forgets
 * it. On a server of its own the hook does nothing: the mail gateway is taken
 * off the machine by the plugin's host remover (remove_mail_gateway.sh), which
 * root runs once the uninstall has finished.
 *
 * The plugin is already inactive here, so its classes do not resolve by name:
 * MailAppGateway is loaded by path.
 *
 * @version 1.3.0 - the gateway's removal from a server is the host remover's alone; the hook no longer calls the helper
 * @version 1.2.0 - a site in a container takes its request away, so its host forgets it (not only stops)
 * @version 1.1.0 - a site in a container asks its host to stop serving it
 * @version 1.0.0
 */

function mail_apps_uninstall() {
	require_once(PathHelper::getIncludePath('plugins/mail_apps/includes/MailAppGateway.php'));
	if (MailAppGateway::inContainer()) {
		// The host serves a container site only while it asks: take the request
		// away, and the host stops serving it and forgets it within a minute.
		$gone = MailAppGateway::withdrawFromHost();
		if (!$gone['ok']) {
			error_log('mail_apps uninstall: ' . $gone['message']);
		}
		return true;
	}
	return true;
}
?>
