<?php
/**
 * Saved versions (cvn_content_versions) of records deleted for good are
 * deleted: they kept the record's text, which nothing can show again. A record
 * deleted since goes with its versions (ContentVersion::delete_with()).
 *
 * A kind whose table is not on this site is left alone. Idempotent.
 */
function versions_of_deleted_records() {
	$db = DbConnector::get_instance()->get_db_link();
	$kinds = array(
		ContentVersion::TYPE_POST           => array('pst_posts', 'pst_post_id'),
		ContentVersion::TYPE_PAGE_CONTENT   => array('pac_page_contents', 'pac_page_content_id'),
		ContentVersion::TYPE_EMAIL_TEMPLATE => array('emt_email_templates', 'emt_email_template_id'),
		ContentVersion::TYPE_EVENT          => array('evt_events', 'evt_event_id'),
		ContentVersion::TYPE_PAGE           => array('pag_pages', 'pag_page_id'),
		ContentVersion::TYPE_LOCATION       => array('loc_locations', 'loc_location_id'),
		ContentVersion::TYPE_ITEM           => array('itm_items', 'itm_item_id'),
		ContentVersion::TYPE_AGENT_FILE     => array('agf_agent_files', 'agf_agent_file_id'),
	);
	$there = $db->prepare('SELECT to_regclass(?) IS NOT NULL');
	$deleted = 0;
	foreach ($kinds as $type => list($table, $key)) {
		$there->execute(array('public.' . $table));
		if (!$there->fetchColumn()) {
			continue;
		}
		$q = $db->prepare("DELETE FROM cvn_content_versions WHERE cvn_type = ?
			AND NOT EXISTS (SELECT 1 FROM $table WHERE $key = cvn_foreign_key_id)");
		$q->execute(array((string)$type));
		$deleted += $q->rowCount();
	}
	echo "  Deleted $deleted saved version(s) of records that are gone.\n";
	return true;
}
