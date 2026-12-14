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
 *   - an open one with no live record is a leftover, listed first;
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
	array('id' => 'sub-orphan-' . $tag, 'name' => 'test-Joinery-hosted-orphan', 'state' => 'Active'),
	array('id' => 'sub-closed-' . $tag, 'name' => 'test-Joinery-hosted-old', 'state' => 'Closed'),
));

section('the list');
$reply(array($listing));
$rows = MailSubaccountAudit::rows($client);
$by = array();
foreach ($rows as $r) { $by[$r['id']] = $r; }
check(count($rows) === 5, 'every subaccount is listed');
check($by[$sub_live]['standing'] === MailSubaccountAudit::STANDING_IN_USE && !$by[$sub_live]['leftover'] && !$by[$sub_live]['closable']
	&& strpos($by[$sub_live]['record'], 'live-' . $tag) !== false && $by[$sub_live]['used'] === 7,
	'one a live record uses names its site and is no leftover');
check($by[$sub_done]['standing'] === MailSubaccountAudit::STANDING_ENDED && $by[$sub_done]['leftover'] && $by[$sub_done]['closable'],
	'one whose record is released is a leftover, and a test one may be closed');
check($by['sub-orphan-' . $tag]['standing'] === MailSubaccountAudit::STANDING_NO_RECORD && $by['sub-orphan-' . $tag]['closable'],
	'a test one with no record at all may be closed');
check($by['sub-other-' . $tag]['leftover'] && !$by['sub-other-' . $tag]['closable'],
	'one with no record and no test name is shown as a leftover but may not be closed here');
check(!$by['sub-closed-' . $tag]['open'] && !$by['sub-closed-' . $tag]['leftover'], 'a closed one is no leftover');
check($rows[0]['leftover'] && !$rows[4]['open'], 'leftovers come first and closed ones last');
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
