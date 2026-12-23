<?php
/** @joinery-test
 * name: rule_existing_mail_scope
 * tier: test-db
 * env: dev-only
 * needs: []
 * covers: [plugins/mailbox/tasks/ApplyInboundEmailFilters.php]
 */
/**
 * "Also apply to existing mail" reaches received mail only.
 *
 * The task that applies a rule to stored mail walks a mailbox, or a whole
 * domain. A draft and a sent message are in there too, and a rule that deletes
 * or archives by its words must not touch what the member wrote. This pins both
 * scopes, and that the received mail beside them is still reached.
 *
 * Run: php tests/run.php test-db --only=rule_existing_mail_scope
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();
require_once(PathHelper::getIncludePath('plugins/mailbox/tasks/ApplyInboundEmailFilters.php'));

try {
	$suffix = bin2hex(random_bytes(4));
	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'harnesstest-' . $suffix . '.example');
	$domain->set('ied_is_enabled', true);
	$domain->save();
	harness_register_model('InboundEmailDomain', intval($domain->key));
	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', intval($domain->key));
	$alias->set('iea_alias', 'harnesstest_box');
	$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
	$alias->set('iea_is_enabled', true);
	$alias->prepare();
	$alias->save();

	foreach (array('one mailbox' => intval($alias->key), 'the whole domain' => null) as $scope => $alias_id) {
		section('a rule for ' . $scope);
		$rows = array();
		foreach (array('inbound', 'draft', 'outbound') as $direction) {
			$msg = new InboundEmailMessage(NULL);
			$msg->set('iem_ied_inbound_email_domain_id', intval($domain->key));
			$msg->set('iem_iea_inbound_email_alias_id', intval($alias->key));
			$msg->set('iem_sender', 'someone@example.test');
			$msg->set('iem_recipient', 'harnesstest_box@' . $domain->get('ied_domain'));
			$msg->set('iem_subject', 'zebracorn plans');
			$msg->set('iem_direction', $direction);
			$msg->set('iem_message_id_header', '<' . bin2hex(random_bytes(6)) . '@example.test>');
			$msg->save();
			$rows[$direction] = intval($msg->key);
		}
		$rule = new InboundEmailFilter(NULL);
		$rule->set('ief_ied_inbound_email_domain_id', intval($domain->key));
		if ($alias_id !== null) { $rule->set('ief_iea_inbound_email_alias_id', $alias_id); }
		$rule->set('ief_name', 'harnesstest ' . $suffix);
		$rule->set('ief_match_subject', 'zebracorn');
		$rule->set('ief_action_delete', true);
		$rule->set('ief_apply_existing_pending', true);
		$rule->save();
		harness_register_row('ief_inbound_email_filters', 'ief_inbound_email_filter_id', intval($rule->key));

		$result = (new ApplyInboundEmailFilters())->run(array());
		$deleted = array();
		foreach ($rows as $direction => $id) {
			$deleted[$direction] = (new InboundEmailMessage($id, TRUE))->get('iem_delete_time') !== null;
		}
		check($deleted['inbound'] === true, 'the received message is deleted, as the rule says', json_encode($result));
		check($deleted['draft'] === false, 'the draft is left alone');
		check($deleted['outbound'] === false, 'and so is the sent message');
	}
	DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM iel_inbound_email_logs WHERE iel_ied_inbound_email_domain_id = ?')
		->execute(array(intval($domain->key)));
} catch (Throwable $harness_e) {
	check(false, 'the suite ran to completion without throwing',
		get_class($harness_e) . ': ' . $harness_e->getMessage() . ' @ ' . $harness_e->getFile() . ':' . $harness_e->getLine());
}
harness_finish();
?>
