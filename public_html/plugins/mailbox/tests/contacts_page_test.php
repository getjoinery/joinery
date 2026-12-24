<?php
/** @joinery-test
 * name: contacts_page
 * tier: db
 * slow: true
 * env: dev-only
 * needs: []
 * covers: [plugins/mailbox/logic/mailbox_contacts_page_logic.php, public_html/plugins/mailbox/includes/MailboxContacts.php]
 */
/**
 * The Contacts page (/profile/mailbox/contacts) with more contacts than the
 * pickers' list holds (MailboxContacts::MAX_LIST).
 *
 *  - the heading counts every contact, as the downloads do;
 *  - every contact is on exactly one page, in order of name;
 *  - the pencil's address (?edit=) shows the page its contact is on, and the
 *    links between pages do not carry it along;
 *  - an offset past the end shows the last page;
 *  - a mailbox whose contacts fit on one page shows no page links.
 *
 * The page itself is opened in a process of its own (tests/lib/page.php).
 *
 * @version 1.1 - two contacts of one name
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(__DIR__ . '/../../../tests/lib/page.php');
require_once(__DIR__ . '/../../../tests/lib/logic.php');
require_once(PathHelper::getIncludePath('plugins/mailbox/logic/mailbox_contacts_page_logic.php'));

$domain = new InboundEmailDomain(NULL);
$domain->set('ied_domain', 'contactpage-' . bin2hex(random_bytes(4)) . '.example');
$domain->set('ied_is_enabled', true);
$domain->save();
harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$domain->key);

$user = make_user('ContactPage', 0);
$uid = (int)$user->key;
$make_mailbox = function (string $local) use ($domain, $uid): int {
	$a = new InboundEmailAlias(NULL);
	$a->set('iea_ied_inbound_email_domain_id', (int)$domain->key);
	$a->set('iea_alias', $local);
	$a->set('iea_delivery_mode', 'store');
	$a->set('iea_is_enabled', true);
	$a->prepare();
	$a->save();
	harness_register_row('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', (int)$a->key);
	$g = new InboundEmailMailboxGrant(NULL);
	$g->set('ieg_iea_inbound_email_alias_id', (int)$a->key);
	$g->set('ieg_usr_user_id', $uid);
	$g->save();
	harness_register_row(InboundEmailMailboxGrant::$tablename, InboundEmailMailboxGrant::$pkey_column, (int)$g->key);
	return (int)$a->key;
};
$big = $make_mailbox('big');
$small = $make_mailbox('small');
harness_defer(function () use ($uid) {
	DbConnector::get_instance()->get_db_link()->prepare('DELETE FROM imc_mailbox_contacts WHERE imc_usr_user_id = ?')->execute(array($uid));
});

// Fifty more than the pickers read, stored in no order of name.
$total = MailboxContacts::MAX_LIST + 50;
$order = range(1, $total);
shuffle($order);
$csv = "Name,E-mail 1 - Value\r\n";
foreach ($order as $n) {
	$csv .= sprintf("Person %05d,p%05d@many.example\r\n", $n, $n);
}
$svc = new MailboxContacts();
$res = $svc->import($uid, $csv, 'many.csv', $big);
check($res['imported'] === $total, 'fixture: ' . $total . ' contacts', json_encode($res));
$svc->manualAdd($uid, 'one@few.example', $small, 'Only One');

$_SESSION['loggedin'] = 1;
$_SESSION['usr_user_id'] = $uid;
$_SESSION['permission'] = 0;
$page = function (array $input): array {
	return mailbox_contacts_page_logic($input)->data;
};

section('Every contact is counted and on a page');

$seen = array();
$sizes = array();
for ($offset = 0; $offset < $total; $offset += MAILBOX_CONTACTS_PER_PAGE) {
	$v = $page(array('mailbox' => $big, 'offset' => $offset));
	$sizes[] = count($v['contacts']);
	foreach ($v['contacts'] as $c) { $seen[] = $c['name']; }
}
$want = array_map(function ($n) { return sprintf('Person %05d', $n); }, range(1, $total));
check(($v['total'] ?? 0) === $total, 'the page counts all of them', (string)($v['total'] ?? 'none'));
check($seen === $want, 'the pages hold each one once, in order of name', count($seen) . ' shown');
check(max($sizes) === MAILBOX_CONTACTS_PER_PAGE, 'no page holds more than ' . MAILBOX_CONTACTS_PER_PAGE, json_encode($sizes));

// Two of one name on either side of a page's end, wherever the store puts them.
$twins = array_slice($svc->listForMailbox($uid, $big, null)['contacts'], 0, 2);
$db = DbConnector::get_instance()->get_db_link();
$edge = array();
foreach (array(array(1, 2), array(2, 1)) as $uses) {
	foreach ($twins as $i => $c) {
		$db->prepare("UPDATE imc_mailbox_contacts SET imc_display_name = 'Aaron Twin', imc_use_count = ? WHERE imc_mailbox_contact_id = ?")
			->execute(array($uses[$i], $c['id']));
	}
	$edge[] = array_column(array_slice($page(array('mailbox' => $big))['contacts'], 0, 2), 'id');
}
check($edge[0] === $edge[1] && count(array_unique($edge[0])) === 2, 'two of one name keep their places from page to page', json_encode($edge));
foreach ($twins as $c) {
	$db->prepare('UPDATE imc_mailbox_contacts SET imc_display_name = ?, imc_use_count = 0 WHERE imc_mailbox_contact_id = ?')->execute(array($c['name'], $c['id']));
}

section('Where a page opens');

$id_of = array_column($svc->listForMailbox($uid, $big, null)['contacts'], 'id', 'name');
$late = 'Person 01234';
$v = $page(array('mailbox' => $big, 'edit' => $id_of[$late]));
check(in_array($late, array_column($v['contacts'], 'name'), true) && $v['offset'] === 1200, 'a pencil\'s link shows the page its contact is on', (string)$v['offset']);
$next = $v['pager']->get_url('+1');
check(strpos($next, 'edit=') === false && strpos($next, 'offset=1400') !== false && strpos($next, 'mailbox=' . $big) !== false,
	'the next page\'s link names the mailbox and the offset, not the contact', $next);
$v = $page(array('mailbox' => $big, 'offset' => 999999));
check($v['offset'] === 2000 && count($v['contacts']) === 50, 'an offset past the end shows the last page', $v['offset'] . ', ' . count($v['contacts']));
$v = $page(array('mailbox' => $big, 'offset' => -5));
check($v['offset'] === 0 && count($v['contacts']) === MAILBOX_CONTACTS_PER_PAGE, 'and one before the start the first');
$v = $page(array('mailbox' => $big, 'offset' => 1201));
check($v['offset'] === 1200, 'one inside a page shows that page');

section('The page');

$open = function (array $get) use ($uid): array {
	return harness_page_in_child('plugins/mailbox/views/profile/contacts.php',
		array('uri' => '/profile/mailbox/contacts?' . http_build_query($get), 'get' => $get, 'user' => $uid, 'level' => 0));
};
list($html, $status, $err) = $open(array('mailbox' => $big, 'offset' => 2000));
check($status === 200 && strpos($html, number_format($total) . ' contacts') !== false, 'its heading counts them all', $status . ' ' . substr($err, 0, 300));
check(substr_count($html, 'class="mbx-cp-row"') === 50, 'the last page lists the last of them', (string)substr_count($html, 'class="mbx-cp-row"'));
check(preg_match('/<nav class="pagination".*?<\/nav>/s', $html, $nav) === 1 && substr_count($nav[0], '<a ') === 11
	&& strpos($nav[0], 'aria-current="page">11<') !== false, 'with links to the ten other pages and the one before', $nav[0] ?? 'no page links');
check(preg_match('/"offset":\s*2000/', $html) === 1, 'and tells its script where a change comes back to');
list($html, $status) = $open(array('mailbox' => $small));
check($status === 200 && strpos($html, '1 contact<') !== false && strpos($html, 'class="pagination"') === false,
	'a short list has no page links', (string)$status);

harness_finish();
