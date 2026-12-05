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
 * A plugin registers from its includes/bootstrap.php, which is loaded on the
 * command line as well as in a web request:
 *
 *     EmailTemplateVars::provide(array('subscription_cancelled', ...), array('SubscriptionEmails', 'link_vars'));
 *
 * Only values anyone may see belong here (a page's address): a token or a
 * signed link is the sender's to pass, for its own recipient.
 *
 * EmailTemplateRenderer::fill_template() merges them in, on the site (a
 * sandboxed plugin's fill is asked of the site, so it is merged there too).
 *
 * @version 1.0.0
 */
class EmailTemplateVars {

	/** template name => list of callables returning name => value */
	private static $providers = array();

	/**
	 * Supply variables to every send of these templates.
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
		if (class_exists('PluginBootstraps')) {
			PluginBootstraps::load();
		}
		foreach (self::$providers[$template] ?? array() as $vars) {
			$values += (array)$vars();
		}
		return $values;
	}

	/** Forget every provider (tests). */
	public static function forget(): void {
		self::$providers = array();
	}
}
