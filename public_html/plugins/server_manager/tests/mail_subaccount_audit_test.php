<?php
/** @joinery-test
 * name: mail_subaccount_audit
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * The operator's audit of what stands at the mail provider
 * (MailSubaccountAudit, the Mail Subaccounts page):
 *
 *   - every subaccount is listed with the record here that owns it;
 *   - an open one whose record ended, or a test's with none, is a leftover,
 *     listed first;
 *   - an open one with no record that is no test's is not known here: it says
 *     the domains it sends for, and is never called a leftover;
 *   - the subaccount this site sends its own mail through is named as that;
 *   - only a leftover whose name carries the test prefix may be closed from
 *     here: one provider account may serve another management node, whose
 *     customers have no record here;
 *   - the close re-reads the provider and refuses what is not a leftover.
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$db = DbConnector::get_instance()->get_db_link();
$history = array();
$mock = new \GuzzleHttp\Handler\MockHandler(array());
$stack = \GuzzleHttp\HandlerStack::create($mock);
$stack->push(\GuzzleHttp\Middleware::history($history));
$client = new Smtp2GoClient('harness-master-key', new \GuzzleHttp\Client(array('handler' => $stack)));
$reply = function (array $bodies) use ($mock) {
	foreach ($bodies as $body) {
		$mock->append(new \GuzzleHttp\Psr7\Response(200, array(), json_encode(array('data' => $body))));
	}
};

$owner = make_user('AuditOwner');
$tag = substr(md5(uniqid('', true)), 0, 6);
$sub_live = 'sub-live-' . $tag;
$sub_done = 'sub-done-' . $tag;
$make_row = function (string $host, string $state, string $sub) use ($owner) {
	$key = make_machine_key($owner->key, 'Joinery services', 3);
	$row = JoineryServices::tenant($owner->key, (int)$key['api_key']->key, 'mail', $host);
	$row->set('svt_state', $state);
	$row->set('svt_provider_subaccount_id', $sub);
	$row->save();
	harness_register_row('svt_service_tenants', 'svt_service_tenant_id', $row->key);
	return $row;
};
$make_row('live-' . $tag . '.example.com', ServiceTenant::STATE_ACTIVE, $sub_live);
$make_row('done-' . $tag . '.example.com', ServiceTenant::STATE_RELEASED, $sub_done);

$listing = array('subaccounts' => array(
	array('id' => $sub_live, 'name' => 'test-Joinery-services-live', 'state' => 'Active', 'plan_used' => 7, 'plan_size' => 2000),
	array('id' => $sub_done, 'name' => 'test-Joinery-services-done', 'state' => 'Active', 'plan_used' => 0, 'plan_size' => 2000),
	array('id' => 'sub-other-' . $tag, 'name' => 'Joinery-hosted-customer-example-com', 'state' => 'Active'),
	array('id' => 'sub-own-' . $tag, 'name' => 'thissite-own-mail', 'state' => 'Active', 'plan_used' => 14),
	array('id' => 'sub-orphan-' . $tag, 'name' => 'test-Joinery-hosted-orphan', 'state' => 'Active'),
	array('id' => 'sub-closed-' . $tag, 'name' => 'test-Joinery-hosted-old', 'state' => 'Closed'),
));

section('the list');
$sender = function (string $name, bool $lent = false) {
	return array('from_master' => $lent, 'domain' => array('fulldomain' => $name));
};
harness_set_setting_mem('email_service', 'smtp2go');
harness_set_setting_mem('defaultemail', 'info@Mail.Thissite.example');
$reply(array($listing,
	array('domains' => array($sender('mail.othernode.example'), $sender('lent.example', true))),
	array('domains' => array($sender('mail.thissite.example')))));
$rows = MailSubaccountAudit::rows($client);
$by = array();
foreach ($rows as $r) { $by[$r['id']] = $r; }
check(count($rows) === 6, 'every subaccount is listed');
$asked = array();
foreach ($history as $call) {
	if (ltrim($call['request']->getUri()->getPath(), '/') === 'domain/view') {
		$asked[] = json_decode((string)$call['request']->getBody(), true)['subaccount_id'] ?? '';
	}
}
check($asked === array('sub-other-' . $tag, 'sub-own-' . $tag), 'only the ones with no record and no test name are asked for their domains', $asked);
check($by[$sub_live]['standing'] === MailSubaccountAudit::STANDING_IN_USE && !$by[$sub_live]['leftover'] && !$by[$sub_live]['closable']
	&& strpos($by[$sub_live]['record'], 'live-' . $tag) !== false && $by[$sub_live]['used'] === 7,
	'one a live record uses names its site and is no leftover');
check($by[$sub_done]['standing'] === MailSubaccountAudit::STANDING_ENDED && $by[$sub_done]['leftover'] && $by[$sub_done]['closable'],
	'one whose record is released is a leftover, and a test one may be closed');
check($by['sub-orphan-' . $tag]['standing'] === MailSubaccountAudit::STANDING_NO_RECORD && $by['sub-orphan-' . $tag]['closable'],
	'a test one with no record at all may be closed');
$other = $by['sub-other-' . $tag];
check($other['unknown'] && !$other['leftover'] && !$other['closable'] && $other['sends_for'] === array('mail.othernode.example'),
	'one with no record and no test name is not known here, says what it sends for, and is no leftover', $other);
$own = $by['sub-own-' . $tag];
check($own['standing'] === MailSubaccountAudit::STANDING_OWN_MAIL && !$own['leftover'] && !$own['unknown'] && !$own['closable']
	&& strpos($own['record'], 'mail.thissite.example') !== false, 'the one this site sends its own mail through is named as that', $own);
check(!$by['sub-closed-' . $tag]['open'] && !$by['sub-closed-' . $tag]['leftover'], 'a closed one is no leftover');
check($rows[0]['leftover'] && $rows[1]['leftover'] && $rows[2]['unknown'] && !$rows[5]['open'],
	'leftovers come first, then the ones not known here, and closed ones last');
harness_set_setting_mem('email_service', 'mailgun');
harness_set_setting_mem('email_fallback_service', 'postfix');
$mock->reset();
$reply(array($listing));
$mock->append(new \GuzzleHttp\Psr7\Response(500, array(), '{}'));
$reply(array(array('domains' => array($sender('mail.thissite.example')))));
$by = array();
foreach (MailSubaccountAudit::rows($client) as $r) { $by[$r['id']] = $r; }
check($by['sub-other-' . $tag]['unknown'] && $by['sub-other-' . $tag]['sends_for'] === null,
	'domains the provider would not give are said to be unread, not absent');
check($by['sub-own-' . $tag]['unknown'], 'a site whose mail goes another way does not claim a subaccount of its domain');
check(MailSubaccountAudit::isTestName('test-Joinery-hosted-a-example-com') && !MailSubaccountAudit::isTestName('testing-co-example-com')
	&& !MailSubaccountAudit::isTestName('Joinery-services-a-example-com'), 'a test name starts test-');

section('the close');
$history = array();
$reply(array($listing, array()));
$name = MailSubaccountAudit::closeLeftover($client, 'sub-orphan-' . $tag);
$last = end($history);
check($name === 'test-Joinery-hosted-orphan' && ltrim($last['request']->getUri()->getPath(), '/') === 'subaccount/close'
	&& (json_decode((string)$last['request']->getBody(), true)['id'] ?? '') === 'sub-orphan-' . $tag, 'a test leftover is closed at the provider');
foreach (array(
	array($sub_live, 'still uses it', 'one in use'),
	array('sub-other-' . $tag, 'test prefix', 'one without the test name'),
	array('sub-closed-' . $tag, 'already closed', 'one already closed'),
	array('sub-nobody', 'no longer lists', 'one the provider does not list'),
) as $case) {
	$history = array();
	$reply(array($listing));
	$refused = '';
	try { MailSubaccountAudit::closeLeftover($client, $case[0]); } catch (\Throwable $e) { $refused = $e->getMessage(); }
	check(strpos($refused, $case[1]) !== false && count($history) === 1, $case[2] . ' is refused, and nothing is closed', $refused);
}

harness_finish();
