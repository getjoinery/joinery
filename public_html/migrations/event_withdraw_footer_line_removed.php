<?php
/**
 * The footers' "withdraw from the event to unsubscribe" line is removed from
 * every stored template. Nothing ever set the variable that shows it
 * (evr_event_registrant_id), so the line was never in a sent email; a row an
 * admin edited carries the same unreachable block and loses it too. Where a
 * footer said something else to everyone who was not an event registrant,
 * that text stays, without its condition.
 *
 * Idempotent: a row without the block is not written.
 */
function event_withdraw_footer_line_removed() {
	$db = DbConnector::get_instance()->get_db_link();
	$rows = $db->query("SELECT emt_email_template_id, emt_name, emt_body FROM emt_email_templates
		WHERE emt_body LIKE '%evr_event_registrant_id%'")->fetchAll(PDO::FETCH_ASSOC);
	$update = $db->prepare('UPDATE emt_email_templates SET emt_body = ?, emt_update_time = NOW() WHERE emt_email_template_id = ?');
	$changed = array();
	foreach ($rows as $row) {
		$body = (string)$row['emt_body'];
		$body = preg_replace('/\{evr_event_registrant_id\}.*?\{end evr_event_registrant_id\}[ \t]*\r?\n?(\r?\n)?/s', '', $body);
		$body = preg_replace('/\{~evr_event_registrant_id\}\r?\n?(.*?)\{end ~evr_event_registrant_id\}\r?\n?/s', '$1', $body);
		if ($body !== null && $body !== $row['emt_body']) {
			$update->execute(array($body, (int)$row['emt_email_template_id']));
			$changed[] = $row['emt_name'];
		}
	}
	echo $changed
		? '  Removed the event withdraw footer line from: ' . implode(', ', $changed) . "\n"
		: "  No stored template holds the event withdraw footer line.\n";
	return true;
}
