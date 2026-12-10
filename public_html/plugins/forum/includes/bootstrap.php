<?php
/**
 * Forum plugin bootstrap — the plugin's declared load point (the top-level
 * `bootstrap` key in plugin.json), loaded once per request by PluginBootstraps
 * whenever a registry needs the plugin's callbacks live.
 *
 * It names the forum's space type, so the shared mention picker can take
 * 'forum_category:{id}', and counts the posts waiting for approval beside
 * their admin menu entry. Topics and categories are declared as SEO entities
 * in plugin.json (contracts.seo_entity).
 *
 * @version 1.1.0 - topics and categories are declared as SEO entities in plugin.json
 * @version 1.0.0
 */

SpaceAccess::registerType('forum_category', 'ForumCategory');


if (class_exists('ContentReportRegistry')) {
	ContentReportRegistry::register(new ForumReportHandler());
}

if (class_exists('AdminMenuCounts')) {
	AdminMenuCounts::register('forum-admin-held', function () {
		$q = DbConnector::GetPreparedStatement('SELECT COUNT(*) FROM fpo_forum_posts fpo
			JOIN ftp_forum_topics ftp ON ftp.ftp_forum_topic_id = fpo.fpo_ftp_forum_topic_id AND ftp.ftp_delete_time IS NULL
			WHERE fpo.fpo_is_approved = FALSE AND fpo.fpo_delete_time IS NULL');
		$q->execute();
		return (int)$q->fetchColumn();
	});
}
