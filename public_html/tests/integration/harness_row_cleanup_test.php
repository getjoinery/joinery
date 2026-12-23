<?php
/** @joinery-test
 * name: harness_row_cleanup
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * What the harness leaves of a fixture whose model refuses the delete.
 *
 * harness_register_row() deletes through the model, and by SQL when the model
 * refuses: a group a subscription tier still names, say. The SQL delete runs
 * no deletion rule, so harness_apply_reference_rules() does their work first:
 * no row may be left naming the one that goes.
 *
 * Run: php tests/run.php test-db --filter=harness_row_cleanup
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
$user = make_user_row('hrc' . $suffix);
$tier = new SubscriptionTier(NULL);
foreach (array('sbt_name' => 'hrc_' . $suffix, 'sbt_display_name' => 'HRC', 'sbt_tier_level' => 9300, 'sbt_is_active' => true) as $k => $v) {
	$tier->set($k, $v);
}
$tier->save();
$tier->load();
$group_id = (int)$tier->get('sbt_grp_group_id');
$tier->addUser($user->key, 'admin');

$count = function (string $sql) use ($group_id): int {
	$q = DbConnector::get_instance()->get_db_link()->prepare($sql);
	$q->execute(array($group_id));
	return (int)$q->fetchColumn();
};
$members = 'SELECT count(*) FROM grm_group_members WHERE grm_grp_group_id = ?';
$groups = 'SELECT count(*) FROM grp_groups WHERE grp_group_id = ?';

section('A group a tier still names, with a member');

check($group_id > 0 && $count($members) === 1, 'the tier has its group, and the user is in it (precondition)');
$refused = false;
try { (new Group($group_id, TRUE))->permanent_delete(); } catch (\Throwable $e) { $refused = true; }
check($refused && $count($groups) === 1, 'the model refuses to delete the group (precondition)');

// The teardown of this one row, run here so that what it leaves can be read.
$before = count($GLOBALS['__harness']['deferred']);
harness_register_row('grp_groups', 'grp_group_id', $group_id);
$teardown = array_pop($GLOBALS['__harness']['deferred']);
check(count($GLOBALS['__harness']['deferred']) === $before, 'one row registered is one teardown step (precondition)');
ob_start();
$teardown();
$said = (string)ob_get_clean();
check(strpos($said, 'would not delete through the model') !== false && $count($groups) === 0, 'registered, it is deleted all the same', $said);
check($count($members) === 0, 'and its member row went with it');
$left = new SubscriptionTier($tier->key, TRUE);
check(!$left->key, 'as did the tier that named it');

harness_finish();
