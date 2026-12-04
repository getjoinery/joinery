<?php
/**
 * PluginAreaWord and MultiPluginAreaWord — which public word each plugin
 * area answers at (specs/plugin_page_addresses.md §2.4).
 *
 * One row per area that has a word: the scope it lives in (public:
 * /{word}/...; profile: /profile/{word}/...), the word (the area's manifest
 * "word" or "fallback"), and the plugin area holding it. A scope and word
 * together are held once. The row keeps the word with the area that got it
 * first, so a plugin activated later cannot take it.
 *
 * Written only through PluginAreas::assign(), which asks
 * AddressSpace::holder() before a word is taken.
 *
 * @version 1.1 - no status column: a row is the word an area got
 * @version 1.0
 */

class PluginAreaWord extends SystemBase {
	public static $prefix = 'paw';
	public static $tablename = 'paw_plugin_area_words';
	public static $access_class = 'config';
	public static $pkey_column = 'paw_plugin_area_word_id';

	public static $field_specifications = array(
		'paw_plugin_area_word_id' => array('type' => 'int8', 'is_nullable' => false, 'serial' => true, 'is_primary_key' => true),
		'paw_scope'       => array('type' => 'varchar(16)', 'is_nullable' => false, 'required' => true,
			'unique_with' => array('paw_word')),
		'paw_word'        => array('type' => 'varchar(64)', 'is_nullable' => false, 'required' => true),
		'paw_plugin'      => array('type' => 'varchar(128)', 'is_nullable' => false, 'required' => true, 'index' => true),
		'paw_area'        => array('type' => 'varchar(64)', 'is_nullable' => false, 'required' => true),
		'paw_create_time' => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
	);
}

class MultiPluginAreaWord extends SystemMultiBase {
	protected static $model_class = 'PluginAreaWord';
}
