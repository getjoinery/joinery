<?php
/** @joinery-test
 * name: plugin_compatibility_notice
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [public_html/includes/PluginCompatibilityNotice.php, public_html/includes/PluginCompatibilityState.php]
 */
/**
 * The admin notice for what the compatibility check did
 * (includes/PluginCompatibilityNotice.php), and the stored state's small
 * rules (includes/PluginCompatibilityState.php). No database: the notice is
 * given rows.
 *
 * Run: php tests/run.php --filter=plugin_compatibility_notice
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$item = array('target' => 'mailbox', 'kind' => 'method', 'name' => 'MailboxAddress::for_user', 'where' => 'includes/Reports.php:41');
$item2 = array('target' => 'mailbox', 'kind' => 'constant', 'name' => 'MailboxAddress::KIND', 'where' => 'includes/Reports.php:50');
$row = function (string $name, string $display, bool $active, array $state): array {
	return array('name' => $name, 'display' => $display, 'active' => $active, 'state' => $state);
};
$mailbox = $row('mailbox', 'Mailbox', true, array());

section('Silence is the normal state');
check(PluginCompatibilityNotice::forRows(array()) === '', 'no rows, no notice');
check(PluginCompatibilityNotice::forRows(array($mailbox)) === '', 'a plugin that fits says nothing');
check(PluginCompatibilityNotice::forRows(array($mailbox, $row('reports', 'Mail Reports', false, array('items' => array($item))))) === '',
	'a plugin that is off with something missing, and was not switched off by the check, says nothing');
check(PluginCompatibilityNotice::forRows(array($row('reports', 'Mail Reports', true, array('overridden' => array($item))))) === '',
	'a plugin switched on over its items says nothing');
check(PluginCompatibilityNotice::forRows(array($row('reports', 'Mail Reports', true, array('note' => 'Came back on by itself on 16 Dec 2026.', 'note_kind' => 'back')))) === '',
	'a plugin that came back says nothing here: its row on the Plugins page does');

section('What it says');
$off = PluginCompatibilityNotice::forRows(array($mailbox, $row('reports', 'Mail Reports', false,
	array('off_by_check' => true, 'items' => array($item, $item2), 'time' => '2026-12-15 10:00:00'))));
check(strpos($off, 'Mail Reports was switched off on 15 Dec: Mailbox no longer has 2 things it uses.') !== false, 'a plugin the check switched off, with when, which plugin and how many', strip_tags($off));
check(strpos($off, 'comes back on by itself') !== false && strpos($off, '/admin/admin_plugins') !== false, 'that it comes back by itself, and where to look');
$with = PluginCompatibilityNotice::forRows(array($row('reports', 'Mail Reports', false, array('off_by_check' => true)),
	$row('extra', 'Report Extras', false, array('off_by_check' => true, 'because_of' => 'reports'))));
check(strpos($with, 'Report Extras was switched off with Mail Reports, which it requires.') !== false, 'a plugin that went down with another names it', strip_tags($with));
$left = PluginCompatibilityNotice::forRows(array($mailbox, $row('tools', 'Site Theme Tools', true, array('left_on' => true, 'items' => array($item)))));
check(strpos($left, 'Site Theme Tools is running over Mailbox, which no longer has 1 thing it uses.') !== false && strpos($left, 'active theme needs it') !== false,
	'a plugin left on says why, and that an upgrade may fail', strip_tags($left));
$failed = PluginCompatibilityNotice::forRows(array($row('reports', 'Mail Reports', false, array('note' => 'Could not come back on by itself on 16 Dec 2026: a migration failed', 'note_kind' => 'failed'))));
check(strpos($failed, 'Mail Reports: Could not come back on by itself') !== false, 'a plugin that could not come back keeps its line', strip_tags($failed));
$hostile = PluginCompatibilityNotice::forRows(array($row('reports', '<b>x</b>', false, array('note' => '<script>1</script>', 'note_kind' => 'failed'))));
check(strpos($hostile, '<script>') === false && strpos($hostile, '<b>x</b>') === false, 'names and notes are escaped');

section('The notice is one of core\'s');
AdminNotices::resetForTests();
check(is_string(AdminNotices::render()), 'the header renders with it in the set');

section('The stored state');
check(PluginCompatibilityState::encode(array()) === null, 'nothing to say is NULL');
check(PluginCompatibilityState::encode(array('items' => array(), 'off_by_check' => false, 'time' => 'x')) === null, 'empty keys and a lone time are NULL');
check(PluginCompatibilityState::encode(array('overridden' => array($item))) !== null, 'overridden items are kept');
$marked = array('items' => array($item), 'off_by_check' => true, 'left_on' => true, 'because_of' => 'a', 'from_release' => '1', 'before_run' => array('none' => true), 'overridden' => array($item2));
check(array_keys(PluginCompatibilityState::withoutCheckMarks($marked)) === array('items', 'overridden'), 'a person\'s switch clears the check\'s marks and keeps the items', json_encode(PluginCompatibilityState::withoutCheckMarks($marked)));
check(count(PluginCompatibilityState::openItems(array('items' => array($item, $item2), 'overridden' => array($item2)))) === 1, 'open items leave out the overridden ones');
check(count(PluginCompatibilityState::mergeItems(array($item), array(array('where' => 'elsewhere.php:1') + $item, $item2))) === 2, 'merging keeps one of each item');
check(PluginCompatibilityState::targetsOf(array('uses' => array('a', 'b'), 'extends' => 'b')) === array('a', 'b'), 'targets are the uses list and the parent, once each');

harness_finish();
