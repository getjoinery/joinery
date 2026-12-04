<?php
/**
 * PluginAreaWord and MultiPluginAreaWord — which public word each plugin
 * area answers at (specs/plugin_page_addresses.md §2.4).
 *
 * One row per word: the scope it lives in (public: /{word}/...; profile:
 * /profile/{word}/...), the word, and the plugin area holding it. An active
 * row is the area's public address; a retired row is a word the area used to
 * have, which forwards to its current address until the owner frees it. A
 * scope and word together are held once.
 *
 * Written only through PluginAreas, which asks AddressSpace::holder() before
 * a word is taken.
 *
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
		// 'active' or 'retired'
		'paw_status'      => array('type' => 'varchar(16)', 'is_nullable' => false, 'required' => true),
		'paw_create_time' => array('type' => 'timestamp(6)', 'is_nullable' => false, 'default' => 'now()'),
	);
}

class MultiPluginAreaWord extends SystemMultiBase {
	protected static $model_class = 'PluginAreaWord';
}
