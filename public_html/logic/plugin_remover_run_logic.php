<?php
/**
 * plugin_remover_run — the Plugins page's Run removal again: ask root again to
 * remove an uninstalled plugin's files, after the request its uninstall queued
 * failed.
 *
 * It queues what the uninstall queued (PluginManager::requestRemoval()): a
 * run_plugin_remover root request for a plugin that declares a host remover,
 * which runs it and then removes the files, or a remove_plugin request for the
 * files alone. It returns the request's id, which the page shows in the
 * root-request panel. Root believes only the plugin's name and holds the
 * request to the install it names (PluginRemoval::refusal()), and runs a
 * declared remover under the installer's trust and signature checks
 * (specs/plugin_host_removal.md D6, D7). A second press while one is queued or
 * running returns that one's id. Both are idempotent, so a retry after the
 * operator fixed the cause finishes the job.
 *
 * @version 1.2 - refused once the removal has finished: files here since were put back, and are not to be removed
 * @version 1.1 - a plugin with no host remover too: its remove_plugin request is asked for again; a retry carries
 *                the install id, as the uninstall's request does
 * @version 1.0
 */
function plugin_remover_run_logic(array $input): LogicResult {
	$name = (string)($input['plugin'] ?? '');
	if (!PluginRemoval::is_name($name)) {
		return LogicResult::error('That is not a plugin name.');
	}
	$plugin = Plugin::get_by_plugin_name($name);
	if (!$plugin || !$plugin->is_uninstalled()) {
		return LogicResult::error("The plugin {$name} is not uninstalled here; its removal runs at its uninstall.");
	}
	if (!is_dir(PathHelper::getAbsolutePath('plugins/' . $name))) {
		return LogicResult::error("The plugin {$name} has no files left here; there is nothing to remove.");
	}
	if ($plugin->removal_finished()) {
		return LogicResult::error("The plugin {$name} was removed, and its files were put back since. To remove them again, install it and then uninstall it.");
	}

	$session = SessionControl::get_instance();
	try {
		$id = PluginInstallIdentity::removalPending($name)
			? $plugin->get_remove_request_id()
			: PluginManager::getInstance()->requestRemoval($plugin, (int)$session->get_user_id());
	} catch (\Throwable $e) {
		return LogicResult::error('Could not queue the removal: ' . $e->getMessage());
	}

	return LogicResult::render(array(
		'request_id'    => $id,
		'actor_warning' => RootRequest::actorWarning(),
	));
}

function plugin_remover_run_logic_descriptor(): array {
	return [
		'description' => 'Ask root again to remove an uninstalled plugin\'s files, running its host remover first when it declares one.',
		'mutates'     => true,
		'requires_session' => true,
		'auth'        => [
			'requires_browser_session' => true,
			'min_user_permission'      => 10,
		],
		'input'       => [
			'plugin' => ['type' => 'string', 'required' => true, 'label' => 'Plugin name'],
		],
	];
}
