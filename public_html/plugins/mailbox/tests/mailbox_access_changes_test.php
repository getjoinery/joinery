<?php
/** @joinery-test
 * name: mailbox_access_changes
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/mailbox/includes/MailboxAccessChanges.php, public_html/plugins/mailbox/logic/admin_mailbox_alias_logic.php, public_html/plugins/mailbox/logic/mailbox_filters_logic.php, public_html/plugins/mailbox/includes/mailbox_filters_panel.php, public_html/plugins/mailbox/logic/mailbox_settings_page_logic.php]
 */
/**
 * Opening a mailbox already in use to somebody new is confirmed first, and
 * every change to who gets its mail is written down (MailboxAccessChanges).
 *
 *  - The alias editor: a level-8 admin who adds themselves to somebody's
 *    mailbox, or forwards its mail, is asked; nothing is saved until the tick,
 *    and a tick for one change does not confirm another.
 *  - Nothing is asked for a new mailbox, one nobody uses, one's own, a save
 *    that opens nothing, or taking access away.
 *  - Filters: a new rule, an edited address, a whole domain, the import, and
 *    the question Enable asks.
 *  - The ways round it: a mailbox in the trash is not edited and its restore is
 *    written down, a forwarding filter made wider is asked, and a mailbox that
 *    stops getting the mail of its address says so.
 *  - The holder sees who did what; a record that cannot be written takes the
 *    change back; no signed-in person, no record.
 *
 * Everything runs in one transaction that is rolled back.
 *
 * Run: php tests/run.php db --filter=mailbox_access_changes
 *
 * @version 1.2 - nor frees the address of one: rename, switch off, trash, delete, its domain, its outside account
 * @version 1.1 - an account in its 30 days after a recovery through DNS opens no mailbox in use
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
require_once(PathHelper::getIncludePath('tests/lib/vault_fixtures.php'));
require_once(PathHelper::getIncludePath('tests/lib/logic.php'));
$has_session = vault_ensure_session();
harness_boot();

if (!PluginHelper::isPluginActive('mailbox')) { harness_skip('mailbox plugin inactive'); harness_finish(); }
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/mailbox_filters_logic.php'));

const MAC_ALIAS = 'plugins/mailbox/logic/admin_mailbox_alias_logic.php';
const MAC_FILTERS = 'plugins/mailbox/logic/mailbox_filters_logic.php';
const MAC_DOMAINS = 'plugins/mailbox/logic/admin_mailbox_domains_logic.php';
const MAC_ACTIONS = 'plugins/mailbox/logic/admin_mailbox_logic.php';

$db = DbConnector::get_instance()->get_db_link();
$session = SessionControl::get_instance();

/** Run $f signed in as $user. */
function mac_as(User $user, callable $f) {
	$session = SessionControl::get_instance();
	$session->set_api_user($user->key);
	try { return $f(); } finally { $session->clear_api_user(); }
}

function mac_mailbox(InboundEmailDomain $domain, string $local, array $holders): InboundEmailAlias {
	$alias = new InboundEmailAlias(NULL);
	$alias->set('iea_ied_inbound_email_domain_id', intval($domain->key));
	$alias->set('iea_alias', $local);
	$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
	$alias->set('iea_is_enabled', true);
	$alias->prepare();
	$alias->save();
	$alias->load();
	InboundEmailMailboxGrant::sync_for_alias(intval($alias->key), $holders);
	return $alias;
}

/** Save the alias editor as $user; $change goes over what the mailbox has now. */
function mac_save(User $user, InboundEmailAlias $alias, array $change): LogicResult {
	$now = new InboundEmailAlias(intval($alias->key), TRUE);
	return mac_as($user, function () use ($now, $change) {
		return harness_call_logic(MAC_ALIAS, 'admin_mailbox_alias_logic', $change + array(
			'edit_primary_key_value' => intval($now->key),
			'iea_ied_inbound_email_domain_id' => intval($now->get('iea_ied_inbound_email_domain_id')),
			'iea_alias' => $now->get('iea_alias'),
			'iea_delivery_mode' => $now->get('iea_delivery_mode'),
			'iea_destinations' => (string)$now->get('iea_destinations'),
			'iea_description' => '',
			'iea_is_enabled' => '1',
			'users_with_access' => InboundEmailMailboxGrant::user_ids_for_alias(intval($now->key)),
		));
	});
}

function mac_filters(User $user, array $input): LogicResult {
	return mac_as($user, function () use ($input) {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		try {
			return mailbox_filters_logic($input, array('base' => '/plugins/mailbox/admin/admin_mailbox_filters', 'operator' => true));
		} finally { unset($_SERVER['REQUEST_METHOD']); }
	});
}

/** The notes written for this mailbox, oldest first. */
function mac_notes(int $alias_id, int $domain_id): array {
	$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT evl_note FROM evl_event_logs WHERE evl_event = ?
		AND (evl_note LIKE ? OR evl_note LIKE ?) ORDER BY evl_event_log_id");
	$q->execute(array(MailboxAccessChanges::EVENT, 'alias=' . $alias_id . ' %', 'alias=0 domain=' . $domain_id . ' %'));
	return $q->fetchAll(PDO::FETCH_COLUMN);
}

function mac_holders(InboundEmailAlias $alias): array {
	$ids = InboundEmailMailboxGrant::user_ids_for_alias(intval($alias->key));
	sort($ids);
	return $ids;
}

function mac_rules(InboundEmailAlias $alias): int {
	return (new MultiInboundEmailFilter(array('alias_id' => intval($alias->key), 'deleted' => false)))->count_all();
}

$db->beginTransaction();
try {
	$holder = make_user('MacHolder');
	$admin = make_user('MacAdmin', 8);
	$other = make_user('MacOther', 5);
	$hid = intval($holder->key); $aid = intval($admin->key); $oid = intval($other->key);
	$domain = new InboundEmailDomain(NULL);
	$domain->set('ied_domain', 'mac-' . bin2hex(random_bytes(4)) . '.example');
	$domain->set('ied_is_enabled', true);
	$domain->save();
	$domain->load();
	$did = intval($domain->key);

	section('A mailbox nobody uses is not asked about');
	$fresh = mac_mailbox($domain, 'fresh', array());
	check(mac_notes(intval($fresh->key), $did) === array(), 'with no signed-in person nothing is written down');
	$r = mac_save($admin, $fresh, array('users_with_access' => array($aid)));
	check((string)$r->redirect !== '' && mac_holders($fresh) === array($aid), 'the first person is added without a question', (string)($r->data['error'] ?? ''));
	check(mac_notes(intval($fresh->key), $did) === array("alias={$fresh->key} domain=$did change=given user=$aid"),
		'and it is written down', json_encode(mac_notes(intval($fresh->key), $did)));

	section('Adding yourself to somebody\'s mailbox');
	$box = mac_mailbox($domain, 'inbox', array($hid));
	$bid = intval($box->key);
	$r = mac_save($admin, $box, array('users_with_access' => array($hid, $aid)));
	$ask = $r->data['confirm_change'] ?? null;
	check(!$r->redirect && is_array($ask) && mac_holders($box) === array($hid), 'the save comes back unsaved, with a question');
	check(is_array($ask) && strpos($ask['text'], $holder->display_name() . ' already uses this mailbox.') === 0
		&& strpos($ask['text'], 'lets you read all its mail') !== false, 'which says who uses it and what the change does', $ask['text'] ?? '');
	check(in_array($aid, $r->data['granted_user_ids'], true), 'the form keeps the person picked');
	check(mac_notes($bid, $did) === array(), 'nothing is written down yet');

	$r = mac_save($admin, $box, array('users_with_access' => array($hid, $aid, $oid), MailboxAccessChanges::FIELD => $ask['key']));
	check(!$r->redirect && mac_holders($box) === array($hid), 'the tick does not confirm a different change');

	$r = mac_save($admin, $box, array('users_with_access' => array($hid, $aid), MailboxAccessChanges::FIELD => $ask['key']));
	$both = array($hid, $aid); sort($both);
	check((string)$r->redirect !== '' && mac_holders($box) === $both, 'with the tick it is saved', (string)($r->data['error'] ?? ''));
	check(mac_notes($bid, $did) === array("alias=$bid domain=$did change=given user=$aid"), 'and written down', json_encode(mac_notes($bid, $did)));

	section('What asks nothing');
	$r = mac_save($admin, $box, array('users_with_access' => array($hid, $aid, $oid)));
	check((string)$r->redirect !== '', 'a mailbox of one\'s own');
	$r = mac_save($admin, $box, array('users_with_access' => array($hid)));
	check((string)$r->redirect !== '' && mac_holders($box) === array($hid), 'taking access away');
	$notes = mac_notes($bid, $did);
	check(in_array("alias=$bid domain=$did change=removed user=$aid", $notes, true)
		&& in_array("alias=$bid domain=$did change=removed user=$oid", $notes, true), 'which is written down', json_encode($notes));
	$count = count($notes);
	$r = mac_save($admin, $box, array('iea_description' => 'a note'));
	check((string)$r->redirect !== '' && count(mac_notes($bid, $did)) === $count, 'a save that opens nothing, which writes nothing down');

	section('An administrator who came into the holder\'s account with Log in as user');
	$session->set_api_user($hid);
	check(MailboxAccessChanges::confirmation($bid, $did, array(), array('away@elsewhere.example')) === null, 'the holder is asked nothing about their own mailbox (precondition)');
	$session->set_initial_user_id($aid);
	check(strpos((string)(MailboxAccessChanges::confirmation($bid, $did, array(), array('away@elsewhere.example'))['text'] ?? ''), $holder->display_name() . ' already uses this mailbox.') === 0,
		'is asked, as somebody whose mailbox it is not');
	MailboxAccessChanges::forwarding($bid, $did, 'by-admin@elsewhere.example');
	$session->clear_api_user();
	$made = array_values(array_filter(MailboxAccessChanges::forMailbox($bid, $did), function ($r) { return strpos($r['what'], 'by-admin@') !== false; }));
	check(count($made) === 1 && $made[0]['who'] === $admin->display_name(), 'and the holder reads the administrator\'s name beside the change', json_encode($made));

	section('Forwarding somebody\'s mail from the editor');
	$forward = array('iea_delivery_mode' => 'forward_and_store', 'iea_destinations' => 'Away@elsewhere.example');
	$r = mac_save($admin, $box, $forward);
	$ask = $r->data['confirm_change'] ?? null;
	check(!$r->redirect && strpos((string)($ask['text'] ?? ''), 'forwards mail that arrives to away@elsewhere.example') !== false,
		'is asked first', $ask['text'] ?? '');
	check((new InboundEmailAlias($bid, TRUE))->get('iea_delivery_mode') === 'store', 'and nothing is saved');
	$r = mac_save($admin, $box, $forward + array(MailboxAccessChanges::FIELD => $ask['key'] ?? ''));
	$notes = mac_notes($bid, $did);
	check((string)$r->redirect !== '' && end($notes) === "alias=$bid domain=$did change=forward to=away@elsewhere.example",
		'with the tick it is saved and written down', json_encode($notes) . ($r->data['error'] ?? ''));
	$r = mac_save($admin, $box, array());
	check((string)$r->redirect !== '' && count(mac_notes($bid, $did)) === count($notes), 'saving it again neither asks nor writes');
	$off = new InboundEmailAlias($bid, TRUE);
	check($off->new_forwards() === array(), 'a stored mailbox starts nothing new');
	$off->set('iea_is_enabled', false);
	$off->set('iea_destinations', 'third@elsewhere.example');
	check($off->new_forwards() === array(), 'nor does one that is switched off');
	$off->set('iea_is_enabled', true);
	check($off->new_forwards() === array('third@elsewhere.example'), 'a new address does');

	section('Filters that forward');
	$rule = array('save_filter' => '1', 'scope' => 'alias:' . $bid, 'ief_match_from' => 'bank@example.com', 'ief_action_forward_to' => 'spy@elsewhere.example');
	$r = mac_filters($admin, $rule);
	$ask = $r->data['confirm_change'] ?? null;
	check(!$r->redirect && is_array($ask) && mac_rules($box) === 0, 'a new one on somebody\'s mailbox is asked first', $r->data['error'] ?? '');
	$r = mac_filters($admin, $rule + array(MailboxAccessChanges::FIELD => $ask['key'] ?? ''));
	$notes = mac_notes($bid, $did);
	check((string)$r->redirect !== '' && mac_rules($box) === 1 && end($notes) === "alias=$bid domain=$did change=forward to=spy@elsewhere.example",
		'with the tick it is saved and written down', json_encode($notes) . ($r->data['error'] ?? ''));
	$f = (new MultiInboundEmailFilter(array('alias_id' => $bid, 'deleted' => false)))->first();
	$r = mac_filters($admin, array('id' => intval($f->key), 'ief_name' => 'renamed') + $rule);
	check((string)$r->redirect !== '' && count(mac_notes($bid, $did)) === count($notes), 'renaming it neither asks nor writes', $r->data['error'] ?? '');
	$r = mac_filters($admin, array('id' => intval($f->key), 'ief_action_forward_to' => 'new@elsewhere.example') + $rule);
	check(!$r->redirect && is_array($r->data['confirm_change'] ?? null), 'a new address on it is asked');
	$r = mac_filters($admin, array('id' => intval($f->key), 'ief_match_from' => '@') + $rule);
	check(!$r->redirect && is_array($r->data['confirm_change'] ?? null)
		&& (new InboundEmailFilter(intval($f->key), TRUE))->get('ief_match_from') === 'bank@example.com', 'so is the same address for more of the mail');
	$r = mac_filters($admin, array('save_filter' => '1', 'scope' => 'alias:' . $bid, 'ief_match_from' => 'x@example.com', 'ief_action_star' => '1'));
	check((string)$r->redirect !== '', 'a filter that forwards nothing is not', $r->data['error'] ?? '');
	$r = mac_as($holder, function () use ($rule) {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		try { return mailbox_filters_logic(array('ief_action_forward_to' => 'mine@elsewhere.example') + $rule, array('base' => '/profile/mailbox/filters')); }
		finally { unset($_SERVER['REQUEST_METHOD']); }
	});
	$notes = mac_notes($bid, $did);
	check((string)$r->redirect !== '' && end($notes) === "alias=$bid domain=$did change=forward to=mine@elsewhere.example",
		'the holder\'s own is not asked, and is written down', json_encode($notes) . ($r->data['error'] ?? ''));

	mac_filters($admin, array('op' => 'toggle', 'id' => intval($f->key), 'scope' => 'alias:' . $bid));
	$rows = mac_as($admin, function () use ($bid) { return _filter_list_rows('alias:' . $bid); });
	$row = array_values(array_filter($rows, function ($row) use ($f) { return $row['id'] === intval($f->key); }))[0];
	check(!$row['enabled'] && strpos($row['confirm_enable'], 'forwards mail that arrives to spy@elsewhere.example') !== false,
		'Enable on a switched-off one asks', $row['confirm_enable']);
	$count = count(mac_notes($bid, $did));
	mac_filters($admin, array('op' => 'toggle', 'id' => intval($f->key), 'scope' => 'alias:' . $bid));
	check(count(mac_notes($bid, $did)) === $count + 1, 'and switching it on is written down');

	section('A filter for the whole domain');
	$r = mac_filters($admin, array('scope' => 'domain:' . $did, 'ief_action_forward_to' => 'all@elsewhere.example') + $rule);
	$ask = $r->data['confirm_change'] ?? null;
	check(!$r->redirect && strpos((string)($ask['text'] ?? ''), 'One mailbox in this domain that is not yours is in use.') === 0,
		'is asked when a mailbox that is not one\'s own is in use', $ask['text'] ?? '');
	$r = mac_filters($admin, array('scope' => 'domain:' . $did, 'ief_action_forward_to' => 'all@elsewhere.example', MailboxAccessChanges::FIELD => $ask['key'] ?? '') + $rule);
	$notes = mac_notes($bid, $did);
	check((string)$r->redirect !== '' && end($notes) === "alias=0 domain=$did change=forward to=all@elsewhere.example", 'and written down', json_encode(end($notes)));

	section('The import');
	$cands = array(
		array('importable' => true, 'fields' => array('ief_action_forward_to' => 'Imp@elsewhere.example')),
		array('importable' => true, 'fields' => array('ief_action_star' => true)),
		array('importable' => true, 'fields' => array('ief_action_forward_to' => 'del@elsewhere.example', 'ief_action_delete' => true)),
	);
	$asked = function (?array $checked) use ($cands, $bid, $did, $admin) {
		return mac_as($admin, function () use ($cands, $checked, $bid, $did) {
			return _filter_import_confirmation($cands, $checked, 'alias:' . $bid, array($bid => $did));
		});
	};
	check(strpos((string)($asked(null)['text'] ?? ''), 'to imp@elsewhere.example.') !== false, 'names the addresses its filters forward to');
	check($asked(array(1, 2)) === null, 'and asks nothing when none of those is among the checked');
	$xml = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom" xmlns:apps="http://schemas.google.com/apps/2006"><entry><title>Mail Filter</title>'
		. '<apps:property name="from" value="a@example.com"/><apps:property name="forwardTo" value="imp@elsewhere.example"/></entry></feed>';
	$before = mac_rules($box);
	$import = array('save_import' => '1', 'scope' => 'alias:' . $bid, 'import_xml' => $xml, 'import_row' => array(0 => '1'));
	$r = mac_filters($admin, $import);
	$ask = $r->data['confirm_change'] ?? null;
	check(!$r->redirect && ($r->data['mode'] ?? '') === 'import_preview' && is_array($ask) && mac_rules($box) === $before,
		'an import without the tick returns to its preview', json_encode(array($r->data['mode'] ?? '', $r->data['error'] ?? '')));
	$r = mac_filters($admin, $import + array(MailboxAccessChanges::FIELD => $ask['key'] ?? ''));
	check((string)$r->redirect !== '' && mac_rules($box) === $before + 1, 'and with it is done', $r->data['error'] ?? '');

	section('A mailbox that stops getting the mail of its address');
	$do = function (string $file, string $function, array $input) use ($admin): LogicResult {
		return mac_as($admin, function () use ($file, $function, $input) { return harness_call_logic($file, $function, $input); });
	};
	$name = $domain->get('ied_domain');
	$moved = mac_mailbox($domain, 'desk', array($hid));
	$mid = intval($moved->key);
	mac_save($admin, $moved, array('iea_alias' => 'desk-old'));
	check(mac_notes($mid, $did) === array("alias=0 domain=$did change=forward to=all@elsewhere.example", "alias=$mid domain=$did change=stopped address=desk@$name"),
		'renamed: its old address is written down', json_encode(mac_notes($mid, $did)));
	$count = count(mac_notes($mid, $did));
	$do(MAC_ACTIONS, 'admin_mailbox_logic', array('action' => 'toggle_enabled', 'iea_inbound_email_alias_id' => $mid));
	$notes = mac_notes($mid, $did);
	check(count($notes) === $count + 1 && end($notes) === "alias=$mid domain=$did change=stopped address=desk-old@$name", 'switched off: so is the one it has');
	$do(MAC_ACTIONS, 'admin_mailbox_logic', array('action' => 'delete', 'iea_inbound_email_alias_id' => $mid));
	check(count(mac_notes($mid, $did)) === $count + 1, 'one that was already off stops nothing in the trash');
	$seen = mac_as($holder, function () use ($mid, $did) { return array_column(MailboxAccessChanges::forMailbox($mid, $did), 'what'); });
	check(in_array("Stopped mail to desk@$name from reaching this mailbox", $seen, true), 'and the holder reads it in words', json_encode($seen));

	section('A mailbox in the trash');
	$binned = new InboundEmailDomain(NULL);
	$binned->set('ied_domain', 'mac-bin-' . bin2hex(random_bytes(4)) . '.example');
	$binned->set('ied_is_enabled', true);
	$binned->save();
	$binned->load();
	$nid = intval($binned->key);
	$trash = mac_mailbox($binned, 'inbox', array($hid));
	$forwards = mac_mailbox($binned, 'sales', array($hid));
	$tid = intval($trash->key); $sid = intval($forwards->key);
	$forwards = new InboundEmailAlias($sid, TRUE);
	$forwards->set('iea_delivery_mode', 'forward_and_store');
	$forwards->set('iea_destinations', 'away@elsewhere.example');
	$forwards->save();
	$do(MAC_DOMAINS, 'admin_mailbox_domains_logic', array('action' => 'delete', 'ied_inbound_email_domain_id' => $nid));
	check(mac_notes($tid, $nid) === array("alias=$tid domain=$nid change=stopped address=inbox@" . $binned->get('ied_domain')),
		'deleting its domain is written down on it', json_encode(mac_notes($tid, $nid)));
	mac_save($admin, $trash, array('iea_delivery_mode' => 'forward_and_store', 'iea_destinations' => 'spy@elsewhere.example'));
	check((new InboundEmailAlias($tid, TRUE))->get('iea_delivery_mode') === 'store', 'it is not edited there');
	$do(MAC_DOMAINS, 'admin_mailbox_domains_logic', array('action' => 'undelete', 'ied_inbound_email_domain_id' => $nid));
	$notes = mac_notes($sid, $nid);
	check(!(new InboundEmailAlias($tid, TRUE))->get('iea_delete_time') && !(new InboundEmailAlias($sid, TRUE))->get('iea_delete_time'),
		'restoring the domain brings its mailboxes back');
	check(end($notes) === "alias=$sid domain=$nid change=forward to=away@elsewhere.example", 'and writes down where one of them forwards', json_encode($notes));

	section('A domain renamed or switched off');
	$bin_name = $binned->get('ied_domain');
	$edit = function (array $change) use ($do, $nid): LogicResult {
		$now = new InboundEmailDomain($nid, TRUE);
		// A null field is left out, as a form leaves out a box that is not ticked.
		return $do(MAC_DOMAINS, 'admin_mailbox_domains_logic', array_filter($change + array('edit_primary_key_value' => $nid, 'ied_inbound_email_domain_id' => $nid,
			'domain_type' => 'custom', 'ied_domain' => $now->get('ied_domain'), 'ied_is_enabled' => '1', 'ied_catch_all_mode' => 'forward',
			'ied_catch_all_address' => '', 'ied_reject_unmatched' => '1', 'ied_security_level' => 'standard'), function ($v) { return $v !== null; }));
	};
	$count = count(mac_notes($tid, $nid));
	$edit(array());
	check(count(mac_notes($tid, $nid)) === $count, 'a save that changes neither writes nothing');
	$r = $edit(array('ied_domain' => 'old-' . $bin_name));
	$notes = mac_notes($tid, $nid); $others = mac_notes($sid, $nid);
	check(count($notes) === $count + 1 && end($notes) === "alias=$tid domain=$nid change=stopped address=inbox@$bin_name"
		&& end($others) === "alias=$sid domain=$nid change=stopped address=sales@$bin_name",
		'renamed: every mailbox in it says its address is gone', json_encode(array($notes, $others)) . ($r->data['error'] ?? ''));
	$edit(array('ied_is_enabled' => null));
	$notes = mac_notes($tid, $nid);
	check(!(new InboundEmailDomain($nid, TRUE))->get('ied_is_enabled') && count($notes) === $count + 2
		&& end($notes) === "alias=$tid domain=$nid change=stopped address=inbox@old-$bin_name", 'switched off: so it does again', json_encode($notes));
	$edit(array());
	check((new InboundEmailDomain($nid, TRUE))->get('ied_is_enabled') && count(mac_notes($tid, $nid)) === $count + 2, 'and on again writes nothing');

	section('A grant written by itself');
	mac_as($admin, function () use ($tid, $aid) {
		$grant = new InboundEmailMailboxGrant(NULL);
		$grant->set('ieg_iea_inbound_email_alias_id', $tid);
		$grant->set('ieg_usr_user_id', $aid);
		$grant->save();
	});
	$notes = mac_notes($tid, $nid);
	check(end($notes) === "alias=$tid domain=$nid change=given user=$aid", 'is written down too', json_encode($notes));
	$leaver = make_user('MacLeaver');
	$lid = intval($leaver->key);
	InboundEmailMailboxGrant::sync_for_alias($tid, array($hid, $lid));
	mac_as($leaver, function () use ($lid) { (new User($lid, TRUE))->permanent_delete(); });
	$notes = mac_notes($tid, $nid);
	check(end($notes) === "alias=$tid domain=$nid change=removed user=$lid", 'and so is one that goes with its account', json_encode($notes));
	$seen = mac_as($holder, function () use ($tid, $nid) { return MailboxAccessChanges::forMailbox($tid, $nid); });
	check(($seen[0]['what'] ?? '') === 'Took access away from A removed account', 'which still reads as a sentence', json_encode($seen[0] ?? null));

	section('Who sees it');
	$r = mac_as($holder, function () { return harness_call_logic('plugins/mailbox/logic/mailbox_settings_page_logic.php', 'mailbox_settings_page_logic', array(), 'GET'); });
	$seen = $r->data['access_changes'][$bid] ?? array();
	$what = array_column($seen, 'what');
	check(count($seen) === count(mac_notes($bid, $did)) && in_array('Gave access to ' . $admin->display_name(), $what, true)
		&& in_array('Took access away from ' . $admin->display_name(), $what, true)
		&& in_array('Set mail to be forwarded to spy@elsewhere.example', $what, true)
		&& in_array('Set a filter that forwards mail of every mailbox in the domain to all@elsewhere.example', $what, true),
		'the holder reads every change in their Email settings', json_encode($what));
	check(in_array($admin->display_name(), array_column($seen, 'who'), true), 'with who made it');
	$r = mac_as($admin, function () use ($bid) { return harness_call_logic(MAC_ALIAS, 'admin_mailbox_alias_logic', array('iea_inbound_email_alias_id' => $bid), 'GET'); });
	check(count($r->data['access_changes'] ?? array()) === count($seen), 'and an admin in the editor');

	section('An account recovered through DNS in the last 30 days');
	$db->prepare("UPDATE usr_users SET usr_dns_recovered_until = NOW() + INTERVAL '10 days' WHERE usr_user_id = ?")->execute(array($aid));
	SessionControl::forget_user($aid);
	$own = mac_mailbox($domain, 'recovered', array($aid));
	$held = function (LogicResult $r): bool { return strpos((string)($r->data['error'] ?? ''), 'recovered through DNS') !== false; };
	$r = mac_save($admin, $own, array('users_with_access' => array($aid, $oid)));
	check($held($r) && mac_holders($own) === array($aid), 'gives its own mailbox to nobody', (string)($r->data['error'] ?? ''));
	$r = mac_save($admin, $own, array('iea_delivery_mode' => InboundEmailAlias::MODE_FORWARD_AND_STORE, 'iea_destinations' => 'later@elsewhere.example'));
	check($held($r) && (string)(new InboundEmailAlias(intval($own->key), TRUE))->get('iea_destinations') === '', 'nor forwards its mail', (string)($r->data['error'] ?? ''));
	$r = mac_filters($admin, array('save_filter' => '1', 'scope' => 'alias:' . $own->key, 'ief_scope' => 'alias:' . $own->key,
		'ief_match_from' => 'a@b.example', 'ief_action_forward_to' => 'later@elsewhere.example', 'ief_is_enabled' => '1'));
	check(mac_rules($own) === 0, 'nor by a filter', json_encode(array($r->redirect, $r->data['error'] ?? null)));
	$rule = new InboundEmailFilter(NULL);
	$rule->set('ief_iea_inbound_email_alias_id', intval($own->key));
	$rule->set('ief_match_from', 'a@b.example');
	$rule->set('ief_action_forward_to', 'later@elsewhere.example');
	$rule->set('ief_is_enabled', true);
	$threw = '';
	try { mac_as($admin, function () use ($rule) { $rule->save(); }); } catch (InboundEmailFilterException $e) { $threw = $e->getMessage(); }
	check(strpos($threw, 'recovered through DNS') !== false, 'which is refused where it is saved', $threw);
	$new = mac_mailbox($domain, 'newcomer', array());
	$r = mac_save($admin, $new, array('users_with_access' => array($oid)));
	check(mac_holders($new) === array($oid), 'a mailbox nobody uses can still be given out', (string)($r->data['error'] ?? ''));

	// Its address is not freed for another either: a new mailbox of that name,
	// or the catch-all, could send the mail anywhere.
	$refused = function (callable $f) use ($admin): string {
		try { mac_as($admin, $f); return ''; } catch (Exception $e) { return $e instanceof DisplayableErrorMessage || $e instanceof InboundImapAccountException ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage(); }
	};
	$is_held = function (string $said): bool { return strpos($said, 'recovered through DNS') !== false; };
	$wid = intval($own->key);
	$r = mac_save($admin, $own, array('iea_alias' => 'recovered-old'));
	check($held($r) && (new InboundEmailAlias($wid, TRUE))->get('iea_alias') === 'recovered', 'renames no mailbox in use', (string)($r->data['error'] ?? ''));
	foreach (array('toggle_enabled' => 'nor switches one off', 'delete' => 'nor puts one in the trash', 'permanent_delete' => 'nor deletes one for good') as $action => $what) {
		$said = $refused(function () use ($action, $wid) { harness_call_logic(MAC_ACTIONS, 'admin_mailbox_logic', array('action' => $action, 'iea_inbound_email_alias_id' => $wid)); });
		$now = new InboundEmailAlias($wid, TRUE);
		check($is_held($said) && $now->key && $now->get('iea_is_enabled') && !$now->get('iea_delete_time'), $what, $said);
	}
	$off = mac_mailbox($domain, 'switchedoff', array());
	$db->prepare('UPDATE iea_inbound_email_aliases SET iea_is_enabled = false WHERE iea_inbound_email_alias_id = ?')->execute(array($off->key));
	$db->prepare('INSERT INTO ieg_inbound_email_mailbox_grants (ieg_iea_inbound_email_alias_id, ieg_usr_user_id) VALUES (?, ?)')->execute(array($off->key, $hid));
	$said = $refused(function () use ($off) { (new InboundEmailAlias(intval($off->key), TRUE))->soft_delete(); });
	check($is_held($said), 'one already switched off still keeps its name', $said);
	$other = mac_mailbox($domain, 'elsewhere', array());
	$feed = new InboundImapAccount(NULL);
	foreach (array('iia_label' => 'mac feed', 'iia_provider_key' => 'imap_generic', 'iia_iea_inbound_email_alias_id' => $wid,
		'iia_imap_host' => 'imap.elsewhere.example', 'iia_username' => 'person@elsewhere.example') as $field => $value) {
		$feed->set($field, $value);
	}
	$feed->save();
	$fid = intval($feed->key);
	$move = function () use ($fid, $other) {
		$account = new InboundImapAccount($fid, TRUE);
		$account->set('iia_iea_inbound_email_alias_id', intval($other->key));
		$account->save();
	};
	$said = $refused($move);
	check($is_held($said) && intval((new InboundImapAccount($fid, TRUE))->get('iia_iea_inbound_email_alias_id')) === $wid,
		'nor points the outside account it reads at another', $said);
	$r = mac_as($admin, function () use ($fid, $wid) {
		return harness_call_logic('plugins/mailbox/logic/admin_mailbox_imap_delete_logic.php', 'admin_mailbox_imap_delete_logic',
			array('iia_inbound_imap_account_id' => $fid, 'also_permadelete_alias_id' => $wid, '_submitted' => '1'));
	});
	check(!(new InboundImapAccount($fid, TRUE))->get('iia_delete_time') && (new InboundEmailAlias($wid, TRUE))->key,
		'and deleting it with that account leaves both', (string)$r->redirect);
	$domains = function (array $input) { harness_call_logic(MAC_DOMAINS, 'admin_mailbox_domains_logic', $input); };
	$form = array('edit_primary_key_value' => $did, 'ied_inbound_email_domain_id' => $did, 'domain_type' => 'custom', 'ied_domain' => $domain->get('ied_domain'),
		'ied_is_enabled' => '1', 'ied_catch_all_mode' => 'forward', 'ied_catch_all_address' => '', 'ied_reject_unmatched' => '1', 'ied_security_level' => 'standard');
	foreach (array('renamed' => array('ied_domain' => 'gone-' . $domain->get('ied_domain')), 'switched off' => array('ied_is_enabled' => null),
		'made an outside provider\'s' => array('ied_is_imap_source' => true)) as $what => $change) {
		$said = $refused(function () use ($did, $change) {
			$row = new InboundEmailDomain($did, TRUE);
			foreach ($change as $field => $value) { $row->set($field, $value ?? false); }
			$row->prepare();
			$row->save();
		});
		$now = new InboundEmailDomain($did, TRUE);
		check($is_held($said) && $now->is_authoritative() && $now->get('ied_domain') === $domain->get('ied_domain'), 'its domain is not ' . $what, $said);
	}
	$r = mac_as($admin, function () use ($form) { return harness_call_logic(MAC_DOMAINS, 'admin_mailbox_domains_logic', array('ied_domain' => 'gone-' . $form['ied_domain']) + $form); });
	check($held($r), 'and the domain form says why', (string)($r->data['error'] ?? $r->redirect));
	foreach (array('nor put in the trash' => function () use ($domains, $did) { $domains(array('action' => 'delete', 'ied_inbound_email_domain_id' => $did)); },
		'nor deleted for good' => function () use ($did) { (new InboundEmailDomain($did, TRUE))->permanent_delete(); }) as $what => $delete) {
		$said = $refused($delete);
		$now = new InboundEmailDomain($did, TRUE);
		check($is_held($said) && $now->key && !$now->get('ied_delete_time') && !(new InboundEmailAlias($wid, TRUE))->get('iea_delete_time'), $what, $said);
	}
	$db->prepare('UPDATE usr_users SET usr_dns_recovered_until = NULL WHERE usr_user_id = ?')->execute(array($aid));
	SessionControl::forget_user($aid);
	$r = mac_save($admin, $own, array('users_with_access' => array($aid, $oid)));
	check(mac_holders($own) === (function ($ids) { sort($ids); return $ids; })(array($aid, $oid)), 'and everything is as before once the 30 days are over', (string)($r->data['error'] ?? ''));
	mac_as($admin, $move);
	$notes = mac_notes($wid, $did);
	check(in_array("alias=$wid domain=$did change=stopped address=person@elsewhere.example", $notes, true),
		'pointing the outside account at another is written down on the mailbox that loses its mail', json_encode($notes));
	mac_as(make_user('MacNine', 9), function () use ($wid) { harness_call_logic(MAC_ACTIONS, 'admin_mailbox_logic', array('action' => 'permanent_delete', 'iea_inbound_email_alias_id' => $wid)); });
	$notes = mac_notes($wid, $did);
	check(!(new InboundEmailAlias($wid, TRUE))->key && end($notes) === "alias=$wid domain=$did change=stopped address=recovered@" . $domain->get('ied_domain'),
		'and so is deleting a mailbox for good', json_encode($notes));

	section('In a request that opened protected mail');
	$hot = mac_mailbox($domain, 'a-mailbox-with-a-rather-long-name-of-its-own-for-this-check', array($hid));
	$tid2 = intval($hot->key);
	SealedEgressGuard::reset();
	SealedEgressGuard::noteScopeOpened($hid);
	SealedEgressGuard::markHot('mail:1:body');
	try {
		$lost = $refused(function () use ($tid2) { (new InboundEmailAlias($tid2, TRUE))->soft_delete(); });
		$typed = $refused(function () use ($tid2, $did) { MailboxAccessChanges::forwarding($tid2, $did, str_repeat('typed', 14) . '@elsewhere.example'); });
	} finally {
		SealedEgressGuard::reset();
	}
	check($lost === '' && (new InboundEmailAlias($tid2, TRUE))->get('iea_delete_time') && count(preg_grep('/change=stopped/', mac_notes($tid2, $did))) === 1,
		'a mailbox can still be put in the trash, and it is written down', $lost);
	check(strpos($typed, 'sealed-derived') !== false, 'a record with an address somebody typed stays guarded', substr($typed, 0, 120));

	section('No record, no change');
	$db->exec('SAVEPOINT mac');
	$db->exec("ALTER TABLE evl_event_logs ADD CONSTRAINT mac_refuse CHECK (evl_event <> 'mail_access_change') NOT VALID");
	$db->exec('SAVEPOINT mac_change');
	$threw = false;
	try { mac_as($admin, function () use ($bid, $hid, $aid) { InboundEmailMailboxGrant::sync_for_alias($bid, array($hid, $aid)); }); }
	catch (\Throwable $e) { $threw = true; }
	check($threw, 'a change whose record is refused is refused with it');
	$db->exec('ROLLBACK TO SAVEPOINT mac_change');
	$threw = false;
	try { mac_as($admin, function () use ($bid) { (new InboundEmailAlias($bid, TRUE))->soft_delete(); }); }
	catch (\Throwable $e) { $threw = true; }
	check($threw, 'and so is taking its address away');
	$db->exec('ROLLBACK TO SAVEPOINT mac');
} finally {
	$db->rollBack();
}

harness_finish();
