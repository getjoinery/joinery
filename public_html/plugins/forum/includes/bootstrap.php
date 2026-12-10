<?php
/**
 * Forum plugin bootstrap — the plugin's declared load point (the top-level
 * `bootstrap` key in plugin.json), loaded once per request by PluginBootstraps
 * whenever a registry needs the plugin's callbacks live.
 *
 * It names the forum's space type, so the shared mention picker can take
 * 'forum_category:{id}'. What else the forum plugs into is declared in
 * plugin.json (contracts).
 *
 * @version 1.2.0 - the report handler and the held-post menu count are declared in plugin.json
 * @version 1.1.0 - topics and categories are declared as SEO entities in plugin.json
 * @version 1.0.0
 */

SpaceAccess::registerType('forum_category', 'ForumCategory');
