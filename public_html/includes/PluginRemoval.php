<?php
/**
 * PluginRemoval — root's half of a plugin uninstall: the checks before a
 * plugin directory is deleted, and the deletion.
 *
 * The web side cannot delete anything under plugins/ (the tree is root's,
 * specs/implemented/read_only_tree.md), so PluginManager::uninstall() records
 * the uninstall on the row and queues a `remove_plugin` root request. The
 * request names a plugin; it proves nothing about who asked, because the queue
 * is writable by the web user. So root does not trust it: before deleting,
 * it checks that the name is a plugin name, that the directory is directly
 * under plugins/ and is a real directory, that the plugin's own manifest does
 * not say is_system, and that the database row says `uninstalled` and not
 * active. Any check failing leaves the directory and says why.
 *
 * Every check takes the plugins directory as an argument so the whole thing
 * is exercised against a scratch tree in tests/unit/root_request_test.php.
 *
 * A request for a directory that is already gone has nothing left to do, and
 * is done, not refused: a plugin's files removed by someone else first (a
 * test removing its own scratch plugin) are as removed as root would leave
 * them.
 *
 * A deleted theme's directory goes the same way (`remove_theme`): is_name(),
 * files_refusal(), already_gone() and remove() are asked for theme/ as for
 * plugins/, and what only a theme has is in ThemeRemoval.
 *
 * @version 1.6 - remove() takes the originals kept for the package as a local fork too (ForkOriginal)
 * @version 1.5 - remove() takes the package's replaced copies too
 * @version 1.4 - is_name() and files_refusal(): the name and directory checks, shared with a theme's removal
 *                (ThemeRemoval); a name ending in a line break is not a name
 * @version 1.3 - refusal() takes the install id the request names, and refuses a row holding another
 *                (spec plugin_install_identity A10)
 * @version 1.2 - declared_remover(): the host_remover a plugin's manifest declares, which decides whether an
 *                uninstall queues run_plugin_remover (remover, then files) or remove_plugin (files alone)
 *                (specs/plugin_host_removal.md D6)
 * @version 1.1 - already_gone(): a removal whose directory is already gone is done (B22: 534 test requests failed)
 * @version 1.0 - specs/post_release_fleet_defects.md B1
 */
class PluginRemoval {

	/**
	 * The host_remover plugins/<name>/plugin.json declares, relative to the
	 * plugin directory, or '' when it declares none (or the manifest cannot be
	 * read). Read from the file, not through PluginHelper: at the uninstall
	 * moment the plugin is inactive and its helper does not resolve.
	 */
	public static function declared_remover(string $name, string $plugins_dir): string {
		if ($name === '' || !Plugin::is_valid_plugin_name($name)) {
			return '';
		}
		$manifest = json_decode((string)@file_get_contents(rtrim($plugins_dir, '/') . '/' . $name . '/plugin.json'), true);
		$declared = is_array($manifest) ? ($manifest['host_remover'] ?? '') : '';
		return is_string($declared) ? $declared : '';
	}

	/**
	 * Whether $name is one directory's name and nothing else: a letter, then
	 * letters, digits, - and _. No path part, no dot, no line break. Every
	 * check here asks this before the name is put in a path.
	 */
	public static function is_name(string $name): bool {
		return preg_match('/^[a-zA-Z][a-zA-Z0-9_-]*\z/', $name) === 1;
	}

	/**
	 * Whether plugins/<name> is already gone: a plugin name, and nothing at
	 * all at that path, not even a link. Then a removal is done.
	 */
	public static function already_gone(string $name, string $plugins_dir): bool {
		if (!self::is_name($name)) {
			return false;
		}
		$path = rtrim($plugins_dir, '/') . '/' . $name;
		return !is_link($path) && !file_exists($path);
	}

	/**
	 * Why <parent>/<name> is not a directory root may remove, or '' when its
	 * files say nothing against it: the name is a name, and the directory is a
	 * real one directly under the parent whose own manifest does not say
	 * is_system. The database half of the answer is the caller's.
	 *
	 * @param string $name       The name from the request
	 * @param string $parent_dir The plugins or the theme directory
	 * @param string $type       'plugin' or 'theme': the manifest's name, and the word in the refusal
	 */
	public static function files_refusal(string $name, string $parent_dir, string $type): string {
		if (!self::is_name($name)) {
			return "'$name' is not a $type name";
		}
		$dir = rtrim($parent_dir, '/') . '/' . $name;
		$shown = basename($parent_dir) . '/' . $name;
		if (is_link($dir)) {
			return "$shown is a symlink, not a $type directory";
		}
		if (!is_dir($dir)) {
			return "$shown does not exist";
		}
		$real_dir = realpath($dir);
		$real_parent = realpath($parent_dir);
		if ($real_dir === false || $real_parent === false || dirname($real_dir) !== $real_parent) {
			return "$shown is not directly under the " . basename($parent_dir) . ' directory';
		}
		$manifest_path = "$dir/$type.json";
		if (is_file($manifest_path)) {
			$manifest = json_decode((string)file_get_contents($manifest_path), true);
			if (is_array($manifest) && !empty($manifest['is_system'])) {
				return "$type '$name' is marked is_system in its manifest; this node cannot be without it";
			}
		}
		return '';
	}

	/**
	 * Why root must not remove plugins/<name>, or '' when it may.
	 *
	 * @param string      $name        The plugin name from the request
	 * @param string      $plugins_dir The plugins directory to check under
	 * @param Plugin|null $row         The plugin's database row, null when there is none
	 * @param string|null $install_id  The install the request was made for (its uninstall); a row
	 *                                 holding another install's id is a later install of the name,
	 *                                 whose files are not this request's to remove
	 * @return string '' or the refusal
	 */
	public static function refusal(string $name, string $plugins_dir, ?Plugin $row, ?string $install_id = null): string {
		$why = self::files_refusal($name, $plugins_dir, 'plugin');
		if ($why !== '') {
			return $why;
		}
		if ($row === null) {
			return "plugin '$name' has no database row; only a row in the uninstalled state is removed";
		}
		if (!$row->is_uninstalled()) {
			return "plugin '$name' is '" . (string)$row->get('plg_status') . "', not uninstalled";
		}
		if ((int)$row->get('plg_active') === 1) {
			return "plugin '$name' is still flagged active";
		}
		if ((bool)$row->get('plg_is_system')) {
			return "plugin '$name' is marked is_system on its row; this node cannot be without it";
		}
		if ($install_id !== null && $install_id !== '' && (string)$row->get('plg_install_id') !== $install_id) {
			return "plugin '$name' was installed again since this removal was asked for; its files are the new install's";
		}
		return '';
	}

	/**
	 * Remove plugins/<name> (or theme/<name>), its replaced copies
	 * (DeploymentHelper::replacedCopies()) and the originals kept for it as a
	 * local fork (ForkOriginal::copies()). The copies go first: a run that
	 * stops at one leaves the package, so the next run does the rest. Never follows a symlink: a link
	 * inside it is unlinked, not descended, so nothing outside the directory is
	 * touched.
	 *
	 * @return int Files and directories removed
	 * @throws RuntimeException when something could not be removed
	 */
	public static function remove(string $name, string $plugins_dir): int {
		$dir = rtrim($plugins_dir, '/') . '/' . $name;
		$removed = 0;
		foreach (DeploymentHelper::replacedCopies(rtrim($plugins_dir, '/'), $name) as $copy) {
			self::remove_tree($copy, $removed);
		}
		foreach (ForkOriginal::copies(rtrim($plugins_dir, '/'), $name) as $copy) {
			self::remove_tree($copy, $removed);
		}
		self::remove_tree($dir, $removed);
		if (file_exists($dir) || is_link($dir)) {
			throw new RuntimeException(basename($plugins_dir) . "/$name is still there after removal");
		}
		return $removed;
	}

	private static function remove_tree(string $path, int &$removed): void {
		if (is_link($path) || !is_dir($path)) {
			if (!@unlink($path)) {
				throw new RuntimeException("could not remove $path");
			}
			$removed++;
			return;
		}
		$entries = @scandir($path);
		if ($entries === false) {
			throw new RuntimeException("could not read $path");
		}
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			self::remove_tree($path . '/' . $entry, $removed);
		}
		if (!@rmdir($path)) {
			throw new RuntimeException("could not remove directory $path");
		}
		$removed++;
	}
}
