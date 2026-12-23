<?php
/**
 * ThemeRemoval — what a theme's deletion checks that a plugin's does not: the
 * theme is not a system theme, not the site's active theme and not its applied
 * look.
 *
 * ThemeManager::deleteTheme() asks keep_reason() before it marks the row and
 * queues a `remove_theme` root request. Root asks refusal() before it deletes
 * theme/<name>: the queue is writable by the web user, so the request is
 * believed about nothing but the name it carries. The name, the directory and
 * the manifest are held to what a plugin's removal is held to
 * (PluginRemoval::files_refusal()), and the row and the two settings are read
 * again by root.
 *
 * Every check takes what it reads as an argument, so the whole thing is
 * exercised against a scratch tree in tests/unit/root_request_test.php.
 *
 * @version 1.0
 */
class ThemeRemoval {

	/**
	 * The themes the site is using, as its settings say this moment.
	 *
	 * @return array{active: string, look: string} '' for a slot that is empty
	 */
	public static function in_use(): array {
		$settings = Globalvars::get_instance();
		return array(
			'active' => trim((string)$settings->get_setting('theme_template', true, true)),
			'look'   => trim((string)$settings->get_setting('theme_look', true, true)),
		);
	}

	/**
	 * Why the site keeps theme $name, in the words the Themes page shows, or
	 * '' when it can be deleted.
	 *
	 * @param Theme $row    The theme's database row
	 * @param array $in_use in_use()
	 */
	public static function keep_reason(string $name, Theme $row, array $in_use): string {
		if ((bool)$row->get('thm_is_system')) {
			return "Cannot delete system theme '$name'. System themes are required for the platform to function.";
		}
		if ($in_use['active'] === $name || (bool)$row->get('thm_is_active')) {
			return "Cannot delete active theme '$name'. Switch to another theme first.";
		}
		if ($in_use['look'] === $name) {
			return "Cannot delete '$name' while it is the applied look. Remove the look first.";
		}
		return '';
	}

	/**
	 * Why root must not remove theme/<name>, or '' when it may.
	 *
	 * @param string     $name       The theme name from the request
	 * @param string     $themes_dir The theme directory to check under
	 * @param Theme|null $row        The theme's database row, null when there is none
	 * @param array      $in_use     in_use()
	 */
	public static function refusal(string $name, string $themes_dir, ?Theme $row, array $in_use): string {
		$why = PluginRemoval::files_refusal($name, $themes_dir, 'theme');
		if ($why !== '') {
			return $why;
		}
		if ($row === null) {
			return "theme '$name' has no database row; only a row in the uninstalled state is removed";
		}
		if (!$row->is_uninstalled()) {
			return "theme '$name' is '" . (string)$row->get('thm_status') . "', not uninstalled";
		}
		return self::keep_reason($name, $row, $in_use);
	}
}
