<?php
/** @joinery-test
 * name: quiet_server_pushes
 * tier: db
 * env: any
 * needs: []
 */
/**
 * A server a site copy keeps quiet (the dormant copy, a site frozen while it
 * switches over, the server the site moved away from) refuses every word that
 * changes it. So the passes that keep a site's settings right ask nothing of
 * it: no job is filed, no credential minted, no attempt counted and no note
 * left. The next pass after it runs again asks as usual.
 *
 * Each pass is run against the same server, quiet each way and then working.
 * Everything runs inside one transaction that is rolled back.
 *
 * @version 1.1 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('plugins/server_manager/tests/fixtures/FakeTrustedRouterClient.php'));
foreach (array('HostedTrialWatch', 'ServiceTenantWatch', 'ManagedDomainWatch', 'ProvisionHostedMail', 'ProvisionHostedAi', 'ProvisionBuyerDns') as $pass) {
	require_once(PathHelper::getIncludePath('plugins/server_manager/includes/provisioning/' . $pass . '.php'));
}

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
EmailSender::$capture = function ($template, $to, $vars) { return true; };
harness_set_setting_mem('server_manager_hosted_ai_allowance_usd', '1.00');
$fake = new FakeTrustedRouterClient();
HostedAiCredit::$client_stand_in = $fake;

$slug = 'qsp-' . bin2hex(random_bytes(4));
$node = new ManagedNode(NULL);
foreach (array(
	'mgn_name' => harness_fixture_name('quiet ' . $slug), 'mgn_slug' => $slug, 'mgn_host' => '203.0.113.9', 'mgn_ssh_user' => 'root',
	'mgn_web_root' => '/var/www/html/' . $slug . '/public_html', 'mgn_uptime_enabled' => false,
	'mgn_agent_public_key' => 'qsp-agent-' . $slug, 'mgn_agent_version' => AgentVocabulary::FLOOR,
	'mgn_agent_primitives' => 'hosted_mail_settings,hosted_plan_notice,hosted_ai_settings,managed_domain_notice,managed_domain_prepare',
) as $column => $value) { $node->set($column, $value); }
$node->save();
$node->load();

$provision = new CustomerCloudProvision(NULL);
foreach (array(
	'cvp_origin' => 'order', 'cvp_external_order_item_id' => random_int(900000000, 999999999), 'cvp_usr_user_id' => 990000 + random_int(0, 9999),
	'cvp_domain' => $slug . '.example.com', 'cvp_slug' => $slug, 'cvp_hosting_mode' => 'operator', 'cvp_buyer_email' => $slug . '@example.com',
	'cvp_status' => 'done', 'cvp_mgn_managed_node_id' => (int)$node->key, 'cvp_mail_state' => 'domain_verified',
	'cvp_smtp2go_subaccount_id' => 'qsp-sub',
) as $column => $value) { $provision->set($column, $value); }
$provision->save();
$provision->load();
$trial = new HostedTrial(NULL);
$trial->set('htr_cvp_customer_cloud_provision_id', (int)$provision->key);
$trial->set('htr_state', HostedTrial::STATE_SUBSCRIBED);
$trial->save();
$domain = new RegisteredDomain(NULL);
$domain->set('rdm_domain', $slug . '.example.com');
$domain->set('rdm_mgn_managed_node_id', (int)$node->key);
$domain->set('rdm_expiry_time', gmdate('Y-m-d H:i:s', time() + 300 * 86400));

/** The provider, counting the SMTP users minted. */
class QspSmtp extends Smtp2GoClient {
	public $minted = 0;
	public function __construct() {}
	public function addSmtpUser(string $subaccount_id, string $username, string $password, bool $sandbox = false): array {
		$this->minted++;
		return array('username' => $username, 'password' => $password, 'id' => $username);
	}
}
class QspBuyerDns extends ProvisionBuyerDns {
	public static function overdue(int $node_id): bool { return true; }
}
$smtp = new QspSmtp();
$mail = new ProvisionHostedMail();
(new ReflectionProperty('ProvisionHostedMail', 'client'))->setValue($mail, $smtp);

$call = function ($object, string $method, ...$args) { return (new ReflectionMethod($object, $method))->invoke($object, ...$args); };
$jobs = function () use ($db, $node): array {
	$q = $db->prepare('SELECT mjb_job_type FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ? ORDER BY 1');
	$q->execute(array((int)$node->key));
	return $q->fetchAll(PDO::FETCH_COLUMN);
};
$passes = array(
	'the hosting banner' => function () use ($call, $provision, $trial) { $call(new HostedTrialWatch(), 'push_banner', $provision, $trial); },
	'the services banner' => function () use ($node) { ServiceTenantWatch::push_node_banner(new ManagedNode($node->key, TRUE)); },
	'the domain notice' => function () use ($call, $domain) { $call(new ManagedDomainWatch(), 'converge_notice', $domain); },
	'the first mail settings' => function () use ($call, $mail, $provision) { $call($mail, 'create_smtp_user', $provision); },
	'the mail settings again' => function () use ($call, $mail, $provision) { $call($mail, 'push_settings', $provision); },
	'the AI credit key' => function () { (new ProvisionHostedAi())->run(array()); },
	'the DNS list' => function () use ($call, $provision) { $call(new QspBuyerDns(), 'advance', $provision); },
);

foreach (array('copy' => 'the dormant copy', 'switching' => 'a site frozen for its switch-over', 'retired' => 'the server the site left') as $state => $what) {
	section(ucfirst($what) . ' is asked nothing');
	$node->set('mgn_install_state', $state);
	$node->save();
	foreach ($passes as $name => $pass) {
		$pass();
		$pass();
		check($jobs() === array(), $name . ': nothing filed', implode(', ', $jobs()));
	}
	$provision->load();
	$account = HostedAiAccount::for_provision($provision->key);
	check($smtp->minted === 0 && count($fake->keys) === 0, 'no mail credential and no AI key is made', $smtp->minted . '/' . count($fake->keys));
	check((string)$provision->get('cvp_mail_state') === 'domain_verified' && trim((string)$provision->get('cvp_mail_error')) === '',
		'the mail setup waits where it was, with no note', (string)$provision->get('cvp_mail_error'));
	check($account === null || ((int)$account->get('hai_attempts') === 0 && trim((string)$account->get('hai_note')) === ''),
		'the AI credit setup counts no attempt and leaves no note', $account ? (string)$account->get('hai_note') : '');
}

section('A key made just before the freeze is not replaced during it');
$account = HostedAiAccount::for_provision($provision->key);
if ($account) {
	$account->set('hai_state', HostedAiAccount::STATE_KEY_CREATED);
	$account->set('hai_key_hash', 'qsp-hash');
	$account->save();
	(new ProvisionHostedAi())->run(array());
	$account->load();
	check((string)$account->get('hai_state') === HostedAiAccount::STATE_KEY_CREATED && (int)$account->get('hai_attempts') === 0
		&& (string)$account->get('hai_key_hash') === 'qsp-hash', 'it waits as it was', (string)$account->get('hai_state'));
	$account->set('hai_state', HostedAiAccount::STATE_PENDING);
	$account->set('hai_key_hash', null);
	$account->save();
} else {
	check(false, 'the AI account of a sold site is opened while its server is quiet');
}

section('Once it runs again, each is asked');
$node->set('mgn_install_state', '');
$node->save();
$want = array('the hosting banner' => 'hosted_plan_notice', 'the domain notice' => 'managed_domain_notice',
	'the first mail settings' => 'hosted_mail_settings', 'the AI credit key' => 'hosted_ai_settings', 'the DNS list' => 'managed_domain_prepare');
foreach ($want as $name => $word) {
	$passes[$name]();
	check(in_array($word, $jobs(), true), $name . ' is sent', implode(', ', $jobs()));
}

$db->rollBack();
harness_finish();
