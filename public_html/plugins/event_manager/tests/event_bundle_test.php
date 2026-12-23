<?php
/** @joinery-test
 * name: event_bundle
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/event_manager/admin/admin_event_bundle_edit.php, public_html/adm/admin_group_edit.php, public_html/data/groups_class.php]
 */
/**
 * Saving an event bundle: its name is kept as well as its events, and a name
 * that is refused leaves the bundle as it was. A group is renamed by the same
 * rules on its own page.
 *
 * Run: php plugins/event_manager/tests/event_bundle_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(__DIR__ . '/../../../tests/lib/page.php');
harness_boot();

$run = bin2hex(random_bytes(4));
$admin = make_user('EbAdmin' . $run, 10);
$group = function (string $name, string $category) use ($admin, $run): Group {
	$g = Group::add_group("Eb $name $run", $admin->key, $category);
	harness_register_model('Group', (int)$g->key);
	return $g;
};
$bundle = $group('Spring', 'event');
$group('Taken', 'event');
$bundle->add_member(900000001);
/** Post a page's form as the admin: the bundle's name and events afterwards. */
$save = function (string $page, Group $g, array $post) use ($admin): array {
	list($html, $status, $err) = harness_page_in_child($page, array('post' => array('edit_primary_key_value' => (string)$g->key) + $post, 'user' => (int)$admin->key, 'level' => 10));
	$now = new Group((int)$g->key, TRUE);
	$members = array();
	foreach ($now->get_member_list() as $m) { $members[] = (int)$m->get('grm_foreign_key_id'); }
	sort($members);
	return array($now->get('grp_name'), $members, $status . ' ' . substr(trim(strip_tags($html . $err)), 0, 200));
};
$edit = 'plugins/event_manager/admin/admin_event_bundle_edit.php';

section('An event bundle');
list($name, $events, $said) = $save($edit, $bundle, array('grp_name' => " Eb Summer $run ", 'event_list' => array('900000002', '900000003')));
check($name === "Eb Summer $run", 'its new name is saved', "$name; $said");
check($events === array(900000002, 900000003), 'with its events', json_encode($events));
list($name, $events, $said) = $save($edit, $bundle, array('grp_name' => "Eb Summer $run", 'event_list' => array('900000002')));
check($name === "Eb Summer $run" && $events === array(900000002), 'saved under the name it has, its events change', "$name; $said");
foreach (array('no name' => '', 'the name of another bundle' => "Eb Taken $run", 'a name over 100 characters' => str_repeat('x', 101)) as $what => $bad) {
	list($name, $events, $said) = $save($edit, $bundle, array('grp_name' => $bad, 'event_list' => array('900000003')));
	check($name === "Eb Summer $run" && $events === array(900000002), "$what is refused, and the bundle stays as it was", "$name; " . json_encode($events) . " $said");
}

section('A group');
$people = $group('People', 'user');
$group('Others', 'user');
list($name) = $save('adm/admin_group_edit.php', $people, array('grp_name' => "Eb Friends $run"));
check($name === "Eb Friends $run", 'its new name is saved', $name);
list($name) = $save('adm/admin_group_edit.php', $people, array('grp_name' => "Eb Others $run"));
check($name === "Eb Friends $run", 'and another group\'s is refused', $name);

harness_finish();
