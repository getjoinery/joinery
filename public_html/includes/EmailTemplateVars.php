<?php
/**
 * EmailTemplateVars — variables a plugin supplies to every send of its email
 * templates, whoever the sender is.
 *
 * A template that links a plugin's page names it through a variable
 * (*subscriptions_url*), built from the plugin's area so it follows the word
 * the site gave it (specs/plugin_page_addresses.md §2.7). Registering the
 * variable here, once, fills it for every sender of the template, so a new
 * sender cannot forget it and ship a dead link. Values the sender passes win.
 *
 * A plugin declares them in its plugin.json, so they are filled on the
 * command line as well as in a web request:
 *
 *     "contracts": { "email_template_vars": [
 *         { "templates": ["subscription_cancelled", ...], "class": "SubscriptionEmails", "method": "link_vars" } ] }
 *
 * The method is public and static, takes no arguments and returns an array
 * of variable name => value.
 *
 * Only values anyone may see belong here (a page's address): a token or a
 * signed link is the sender's to pass, for its own recipient.
 *
 * EmailTemplateRenderer::fill_template() merges them in, on the site (a
 * sandboxed plugin's fill is asked of the site, so it is merged there too).
 *
 * @version 1.1.0 - a plugin's variables are declared in plugin.json (contract email_template_vars); no bootstrap is loaded
 * @version 1.0.0
 */
class EmailTemplateVars {

	/** template name => list of callables returning name => value, named in code */
	private static $providers = array();

	/**
	 * Supply variables to every send of these templates, in code (a test's
	 * stand-in; its values come before the declared ones).
	 *
	 * @param string[] $templates Template names (emt_name)
	 * @param callable $vars      Returns an array of variable name => value
	 */
	public static function provide(array $templates, callable $vars): void {
		foreach ($templates as $template) {
			self::$providers[(string)$template][] = $vars;
		}
	}

	/**
	 * The variables registered for a template, under the sender's own values
	 * (a sender's value for the same name wins).
	 */
	public static function merge(string $template, array $values): array {
		foreach (self::$providers[$template] ?? array() as $vars) {
			$values += (array)$vars();
		}
		try {
			$entries = PluginContracts::entries('email_template_vars');
		} catch (\Throwable $e) {
			error_log('[EmailTemplateVars] the declared variables could not be read: ' . $e->getMessage());
			$entries = array();
		}
		// A provider that throws is the send's to hear: a mail is not sent
		// with its link left empty.
		foreach ($entries as $entry) {
			if (!in_array($template, $entry['templates'], true)) {
				continue;
			}
			$vars = PluginContracts::callableOf($entry);
			if ($vars !== null) {
				$values += (array)call_user_func($vars);
			}
		}
		return $values;
	}

	/** Forget every provider (tests). */
	public static function forget(): void {
		self::$providers = array();
	}
}
