<?php
/**
 * What the support desk's suites share: taking a made-up release back out of
 * the documentation index.
 *
 * @version 1.0
 */

/**
 * Remove releases a test indexed, with the shared sections only they list.
 * A section another release lists stays.
 */
function support_desk_forget_releases(array $releases): void {
	$db = DbConnector::get_instance()->get_db_link();
	foreach ($releases as $release) {
		$db->prepare('DELETE FROM sds_doc_sections s USING sdr_doc_releases r
			WHERE r.sdr_release = ? AND s.sds_doc_section_id = ANY(r.sdr_section_ids::int8[])
				AND NOT EXISTS (SELECT 1 FROM sdr_doc_releases o WHERE o.sdr_release <> r.sdr_release
					AND s.sds_doc_section_id = ANY(o.sdr_section_ids::int8[]))')->execute(array($release));
		$db->prepare('DELETE FROM sds_doc_sections WHERE sds_release = ?')->execute(array($release));
		$db->prepare('DELETE FROM sdr_doc_releases WHERE sdr_release = ?')->execute(array($release));
	}
}
