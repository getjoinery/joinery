<?php
/**
 * The refund email's template in the database a suite runs on, for suites that
 * make a refund: added as the store's migration adds it, and taken away with
 * the suite's rows, when the database has none.
 *
 * Requires tests/lib/harness.php, booted.
 */
function rt_refund_template(): void {
	$rows = new MultiEmailTemplate(array('emt_name' => 'order_refunded'));
	if ($rows->count_all() > 0) {
		return;
	}
	foreach (require PathHelper::getIncludePath('plugins/store/migrations/migrations.php') as $migration) {
		if ($migration['id'] === 'store_004_order_refunded_template') {
			$migration['up'](DbConnector::get_instance());
		}
	}
	foreach (new MultiEmailTemplate(array('emt_name' => 'order_refunded')) as $row) {
		harness_register_row('emt_email_templates', 'emt_email_template_id', $row->key);
	}
}
