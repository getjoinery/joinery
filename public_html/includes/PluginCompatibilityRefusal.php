<?php
/**
 * A plugin's switch-on refused by the compatibility check: it names things
 * the plugin it is built on does not have (PluginCompatibility). Carries the
 * items, so PluginManager::activate() can store them on the plugin's row
 * after the refusal has rolled the switch-on back.
 *
 * @version 1.0
 */
class PluginCompatibilityRefusal extends Exception {

	/** @var array the items that refused it */
	private $items;

	public function __construct(string $plugin, array $items) {
		$this->items = array_values($items);
		$lines = array_map(array('PluginCompatibility', 'describe'), $this->items);
		parent::__construct("Cannot activate plugin '$plugin': " . implode('; ', $lines));
	}

	public function getItems(): array {
		return $this->items;
	}
}
