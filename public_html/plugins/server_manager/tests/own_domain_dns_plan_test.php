<?php
/** @joinery-test
 * name: own_domain_dns_plan
 * tier: db
 * env: any
 * needs: []
 * covers: [plugins/server_manager/logic/profile_sites_logic.php, plugins/server_manager/includes/provisioning/ProvisionBuyerDns.php, includes/dns/DnsPublishBox.php, includes/oauth/consumers/DnsPublishConsumer.php]
 */
/**
 * A hosting buyer who brought their own domain can have its records written
 * for them from their sites page ("Add these records for me"). The plan the
 * box writes is every record the site asks for: the address records in both
 * families where the server has both, the email records, and DMARC while the
 * domain has none. The optional IPv6 line is listed while the name lacks it.
 * A name we registered gets nothing (we publish it ourselves), and neither
 * does a site not built yet, or one that is switched off.
 *
 * @version 1.3 - its rows are named by harness_fixture_name(), so another run leaves them alone while this one lives
 * @version 1.2 - a suspended site's card lists no records
 * @version 1.1 - a site whose mailbox plugin is off (mailbox_inactive) is answered for
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
require_once(PathHelper::getIncludePath('tests/lib/dns_fixtures.php'));
require_once(PathHelper::getIncludePath('plugins/server_manager/logic/profile_sites_logic.php'));
require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));

$suffix = substr(bin2hex(random_bytes(4)), 0, 8);
$domain = 'odp-' . $suffix . '.example.com';

$node = new ManagedNode(NULL);
$node->set('mgn_name', harness_fixture_name('own-domain ' . $suffix));
$node->set('mgn_slug', 'odp-' . $suffix);
$node->set('mgn_host', '203.0.113.' . random_int(2, 250));
$node->set('mgn_ssh_user', 'root');
$node->set('mgn_web_root', '/var/www/html/odp' . $suffix . '/public_html');
$node->set('mgn_container_name', 'odp' . $suffix);
$node->set('mgn_port', 8080);
$node->set('mgn_uptime_enabled', false);
$node->save();
$node->load();
harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', (int)$node->key);
$v4 = (string)$node->get('mgn_host');
$v6 = '2001:db8::' . random_int(16, 4000);

$provision = new CustomerCloudProvision(NULL);
$provision->set('cvp_origin', 'admin');
$provision->set('cvp_usr_user_id', 990000 + random_int(0, 9999));
$provision->set('cvp_domain', $domain);
$provision->set('cvp_slug', 'odp-' . $suffix);
$provision->set('cvp_hosting_mode', 'operator');
$provision->set('cvp_buyer_email', 'odp-' . $suffix . '@example.com');
$provision->set('cvp_status', 'done');
$provision->set('cvp_domain_source', 'own');
$provision->set('cvp_mgn_managed_node_id', (int)$node->key);
$provision->set('cvp_instance_id', 'odp-' . $suffix);
$provision->set('cvp_instance_ip', $v4);
$provision->set('cvp_instance_ipv6', $v6);
$provision->set('cvp_mail_records', json_encode(array(
	array('type' => 'CNAME', 'name' => 's77._domainkey.' . $domain, 'value' => 'dkim.smtp2go.net', 'note' => 'DKIM'),
	array('type' => 'CNAME', 'name' => 'em77.' . $domain, 'value' => 'return.smtp2go.net', 'note' => 'Return path'),
)));
$provision->save();
$provision->load();
// Registered after the node, so teardown (newest first) removes it before the node it points at.
harness_register_row('cvp_customer_cloud_provisions', 'cvp_customer_cloud_provision_id', (int)$provision->key);

section('The list is held until it is whole');
DnsResolver::setBackend(new FakeDnsBackend(array()));
check(ProvisionBuyerDns::applies($provision) && !ProvisionBuyerDns::listed($provision),
	'a built site on its buyer\'s own domain has a list, not shown yet');
$provision->set('cvp_starter_host', true);
check(!ProvisionBuyerDns::applies($provision) && ProvisionBuyerDns::listed($provision),
	'a starter host\'s own row has no list: it is a machine with no site to ask');
$provision->set('cvp_starter_host', false);
check(profile_sites_dns_plan($provision) === null && profile_sites_dns_record($provision) === null
	&& profile_sites_mail_records($provision) === array() && profile_sites_dmarc_record($provision) === null
	&& profile_sites_aaaa_record($provision) === null,
	'no record is listed before the site has said its part: one trip to the registrar');
check(ProvisionBuyerDns::others_settled($provision), 'the sending records are known, so the site can be asked');
$provision->set('cvp_mail_records', null);
$provision->set('cvp_mail_state', 'pending');
check(!ProvisionBuyerDns::others_settled($provision), 'a site whose sending records are still coming is not asked yet');
$provision->set('cvp_mail_state', 'failed');
check(ProvisionBuyerDns::others_settled($provision), 'a mail leg that ended does not hold the list');
$provision->set('cvp_mail_state', null);
$provision->set('cvp_mail_records', json_encode(array(
	array('type' => 'CNAME', 'name' => 's77._domainkey.' . $domain, 'value' => 'dkim.smtp2go.net', 'note' => 'DKIM'),
	array('type' => 'CNAME', 'name' => 'em77.' . $domain, 'value' => 'return.smtp2go.net', 'note' => 'Return path'),
)));

section('The site is asked what its domain needs, and its answer completes the list');
/** The leg with the node's answer supplied, so no agent is needed. */
class OdpBuyerDns extends ProvisionBuyerDns {
	public $job = null;
	/** Set to say the install ended long ago, without waiting for it. */
	public static $late = null;
	protected function latest_job(int $node_id, string $domain): ?array { return $this->job; }
	public static function overdue(int $node_id): bool { return self::$late ?? parent::overdue($node_id); }
}
$provision->save();
$leg = new OdpBuyerDns();
$leg->job = array('mjb_management_job_id' => 0, 'mjb_status' => 'running', 'mjb_create_time' => gmdate('Y-m-d H:i:s'),
	'mjb_completed_time' => null, 'mjb_result' => null);
$leg->run(array('provision_id' => (int)$provision->key));
$provision->load();
check(!ProvisionBuyerDns::listed($provision), 'a site that has been asked and not answered keeps the list held');
$leg->job = array('mjb_management_job_id' => 0, 'mjb_status' => 'completed', 'mjb_create_time' => gmdate('Y-m-d H:i:s'),
	'mjb_completed_time' => gmdate('Y-m-d H:i:s'), 'mjb_result' => json_encode(array('answered' => true, 'ok' => false,
		'records' => array(), 'error' => 'not yet')));
$leg->run(array('provision_id' => (int)$provision->key));
$provision->load();
check(!ProvisionBuyerDns::listed($provision), 'a refusal is not an answer');
$leg->job['mjb_result'] = json_encode(array('answered' => true, 'ok' => true, 'dkim_ready' => false, 'records' => array(
	array('type' => 'SRV', 'name' => '_joinery._tcp.' . $domain, 'value' => '0 5 443 ' . $domain, 'priority' => null, 'note' => 'Direct'))));
$ran = $leg->run(array('provision_id' => (int)$provision->key));
$provision->load();
check(ProvisionBuyerDns::listed($provision) && count((array)ProvisionBuyerDns::site_records($provision)) === 1
	&& $ran['status'] === 'success', 'the answer is kept on the row and the list is shown', json_encode($ran));
$ran = $leg->run(array('provision_id' => (int)$provision->key));
check($ran['status'] === 'skipped', 'a completed list is not asked about again', json_encode($ran));

// A site without the mailbox plugin can never answer: its refusal is the answer.
$kept = $provision->get('cvp_site_dns_records');
$provision->set('cvp_site_dns_records', null);
$provision->set('cvp_site_dns_time', null);
$provision->save();
$leg->job = array('mjb_management_job_id' => 0, 'mjb_status' => 'failed', 'mjb_create_time' => gmdate('Y-m-d H:i:s'),
	'mjb_completed_time' => gmdate('Y-m-d H:i:s'), 'mjb_result' => json_encode(array('answered' => false)),
	'mjb_error_message' => 'Refused by the node: primitive "managed_domain_prepare" refused: no script from '
		. 'public_html/plugins/mailbox can be verified before running as root: it ships no signed release manifest');
$ran = $leg->run(array('provision_id' => (int)$provision->key));
$provision->load();
check(ProvisionBuyerDns::listed($provision) && ProvisionBuyerDns::site_records($provision) === array(),
	'a site with no mailbox plugin is listed with no records of its own', json_encode($ran));
$ran = $leg->run(array('provision_id' => (int)$provision->key));
check($ran['status'] === 'skipped', 'and is not asked again', json_encode($ran));
// The plugin is here but switched off: the script says so, and that is the answer too.
$provision->set('cvp_site_dns_records', null);
$provision->set('cvp_site_dns_time', null);
$provision->save();
$leg->job = array('mjb_management_job_id' => 0, 'mjb_status' => 'failed', 'mjb_create_time' => gmdate('Y-m-d H:i:s'),
	'mjb_completed_time' => gmdate('Y-m-d H:i:s'), 'mjb_error_message' => 'exited with an error: exit status 1',
	'mjb_result' => json_encode(array('answered' => true, 'ok' => false, 'records' => array(),
		'reason' => 'mailbox_inactive', 'error' => 'the mailbox plugin is not active on this site')));
$ran = $leg->run(array('provision_id' => (int)$provision->key));
$provision->load();
check(ProvisionBuyerDns::listed($provision) && ProvisionBuyerDns::site_records($provision) === array(),
	'a site whose mailbox plugin is off is listed with no records of its own', json_encode($ran));
$ran = $leg->run(array('provision_id' => (int)$provision->key));
check($ran['status'] === 'skipped', 'and is not asked again', json_encode($ran));
$leg->job['mjb_result'] = json_encode(array('answered' => true, 'ok' => false, 'records' => array(), 'error' => 'boom'));
$leg->job['mjb_error_message'] = 'Refused by the node: some other refusal';
$provision->set('cvp_site_dns_records', null);
$provision->set('cvp_site_dns_time', null);
$provision->save();
$leg->run(array('provision_id' => (int)$provision->key));
$provision->load();
check(!ProvisionBuyerDns::listed($provision) || ProvisionBuyerDns::site_records($provision) === null,
	'any other failure is not an answer');
// A dormant copy is not the site yet: nothing is asked of it, and its list is not closed.
$odp_jobs = function () use ($node) {
	$q = DbConnector::get_instance()->get_db_link()->prepare(
		'SELECT count(*) FROM mjb_management_jobs WHERE mjb_mgn_managed_node_id = ? AND mjb_job_type = ?');
	$q->execute(array((int)$node->key, ProvisionBuyerDns::JOB_TYPE));
	return (int)$q->fetchColumn();
};
$was_state = $node->get('mgn_install_state');
$node->set('mgn_install_state', 'copy');
$node->save();
$provision->set('cvp_site_dns_records', null);
$provision->set('cvp_site_dns_time', null);
$provision->save();
$leg->job = null;
// However long ago its install ended: an overdue list is closed without the site's records, and a copy's is not.
OdpBuyerDns::$late = true;
$before = $odp_jobs();
$ran = $leg->run(array('provision_id' => (int)$provision->key));
OdpBuyerDns::$late = null;
$provision->load();
check($odp_jobs() === $before && !ProvisionBuyerDns::listed($provision) && $ran['status'] === 'success',
	'a dormant copy is not asked what its domain needs, and its list stays open for when it takes over', json_encode($ran));
$threw = '';
try { JobCommandBuilder::build_managed_domain_prepare($node, array('domain' => $domain)); }
catch (Exception $e) { $threw = $e->getMessage(); }
check(strpos($threw, 'is a dormant copy') !== false, 'and the builder refuses it here, not at the node', $threw);
$node->set('mgn_install_state', $was_state);
$node->save();
$provision->set('cvp_site_dns_records', $kept);
$provision->set('cvp_site_dns_time', gmdate('Y-m-d H:i:s'));
$provision->save();
$provision->set('cvp_domain_source', 'register');
check(ProvisionBuyerDns::applies($provision), 'what decides it is the registration row, not what the buyer chose');
$provision->set('cvp_domain_source', 'own');
$provision->set('cvp_hosting_mode', 'customer');
check(!ProvisionBuyerDns::applies($provision) && ProvisionBuyerDns::listed($provision),
	'a site we did not build has no list of ours to hold');
$provision->set('cvp_hosting_mode', 'operator');

section('The site\'s own records join the list, Joinery Direct among them');
$direct_key = 'v=joinery1; k=k1; p=AAAA';
$provision->set('cvp_site_dns_records', json_encode(array(
	array('type' => 'A', 'name' => $domain, 'value' => '198.51.100.9', 'priority' => null, 'note' => ''),
	array('type' => 'TXT', 'name' => $domain, 'value' => 'v=spf1 mx ~all', 'priority' => null, 'note' => ''),
	array('type' => 'TXT', 'name' => 'mail._domainkey.' . $domain, 'value' => 'v=DKIM1; p=x', 'priority' => null, 'note' => ''),
	array('type' => 'TXT', 'name' => '_dmarc.' . $domain, 'value' => 'v=DMARC1; p=quarantine', 'priority' => null, 'note' => ''),
	array('type' => 'CNAME', 'name' => 'em77.' . $domain, 'value' => 'elsewhere.example', 'priority' => null, 'note' => ''),
	array('type' => 'SRV', 'name' => '_joinery._tcp.' . $domain, 'value' => '0 5 443 ' . $domain, 'priority' => null, 'note' => 'Direct'),
	array('type' => 'TXT', 'name' => '_joinery-key.' . $domain, 'value' => $direct_key, 'priority' => null, 'note' => 'Direct key'),
)));
$provision->set('cvp_site_dns_time', gmdate('Y-m-d H:i:s'));
check(ProvisionBuyerDns::listed($provision), 'the list is shown once the site has answered');
$site_names = array();
$provision->set('cvp_no_mail_server', true);
foreach (ProvisionBuyerDns::site_records_for_buyer($provision, profile_sites_plane_mail_records($provision)) as $r) {
	$site_names[] = $r['type'] . ' ' . $r['name'];
}
check($site_names === array('SRV _joinery._tcp.' . $domain, 'TXT _joinery-key.' . $domain),
	'the site\'s address, signing key, SPF and DMARC give way to ours where we set up sending; a name we list is ours',
	json_encode($site_names));
$provision->set('cvp_no_mail_server', false);
$site_names = array();
foreach (ProvisionBuyerDns::site_records_for_buyer($provision, profile_sites_plane_mail_records($provision)) as $r) {
	$site_names[] = $r['type'] . ' ' . $r['name'];
}
check($site_names === array('TXT ' . $domain, 'TXT mail._domainkey.' . $domain, 'SRV _joinery._tcp.' . $domain, 'TXT _joinery-key.' . $domain),
	'a site with its own mail server keeps its SPF record and its own signing key beside our sending records; its DMARC still gives way',
	json_encode($site_names));
$provision->set('cvp_no_mail_server', true);
$listed = array();
foreach (profile_sites_mail_records($provision) as $r) {
	$listed[] = $r['type'] . ' ' . $r['name'];
}
check(in_array('SRV _joinery._tcp.' . $domain, $listed, true) && in_array('TXT _joinery-key.' . $domain, $listed, true)
	&& in_array('CNAME em77.' . $domain, $listed, true), 'the buyer sees the sending and the Direct records together',
	json_encode($listed));
DnsResolver::setBackend(new FakeDnsBackend(array(
	'_joinery._tcp.' . $domain . '|' . DNS_SRV => array(array('target' => $domain, 'port' => 443, 'pri' => 0, 'weight' => 5)),
	'_joinery-key.' . $domain . '|' . DNS_TXT => array(array('txt' => $direct_key)),
)));
$listed = array();
foreach (profile_sites_mail_records($provision) as $r) {
	$listed[] = $r['type'];
}
check($listed === array('CNAME', 'CNAME'), 'a Direct record that answers in DNS is no longer listed', json_encode($listed));
$provision->set('cvp_mail_records', null);
$own = array();
foreach (ProvisionBuyerDns::site_records_for_buyer($provision, array()) as $r) {
	$own[] = $r['type'] . ' ' . $r['name'];
}
check(count($own) === 6 && !in_array('A ' . $domain, $own, true),
	'a site that sends its own mail keeps every record it named but its address', json_encode($own));
$provision->set('cvp_mail_records', json_encode(array(
	array('type' => 'CNAME', 'name' => 's77._domainkey.' . $domain, 'value' => 'dkim.smtp2go.net', 'note' => 'DKIM'),
	array('type' => 'CNAME', 'name' => 'em77.' . $domain, 'value' => 'return.smtp2go.net', 'note' => 'Return path'),
)));

section('The plan is every record the site asks for');
DnsResolver::setBackend(new FakeDnsBackend(array()));
$plan = profile_sites_dns_plan($provision);
$got = array();
foreach ($plan ? $plan->getRecords() : array() as $r) {
	$got[] = $r->type . ' ' . $r->name . ' ' . $r->value;
}
sort($got);
$want = array(
	'A ' . $domain . ' ' . $v4,
	'AAAA ' . $domain . ' ' . $v6,
	'CNAME em77.' . $domain . ' return.smtp2go.net',
	'CNAME s77._domainkey.' . $domain . ' dkim.smtp2go.net',
	'SRV _joinery._tcp.' . $domain . ' 0 5 443 ' . $domain,
	'TXT _joinery-key.' . $domain . ' ' . $direct_key,
	'TXT _dmarc.' . $domain . ' v=DMARC1; p=none',
);
sort($want);
check($got === $want, 'A and AAAA from the server, both email records, the Direct records, and DMARC while there is none', json_encode($got));

section('What is not in place is said by what it stops');
$sends = array('type' => 'CNAME', 'name' => 'em77.' . $domain, 'sends' => true);
$mx = array('type' => 'MX', 'name' => $domain);
$claim = array('type' => 'TXT', 'name' => '_claim.' . $domain, 'receives' => true);
$spf = array('type' => 'TXT', 'name' => $domain);
$srv = array('type' => 'SRV', 'name' => '_joinery._tcp.' . $domain);
check(profile_sites_records_matter(array($sends)) === 'your site cannot send any email', 'a sending record stops sending, and nothing else');
check(profile_sites_records_matter(array($srv)) === 'other Joinery sites cannot reach yours directly', 'a Joinery Direct record does not put the email in doubt');
check(profile_sites_records_matter(array($claim)) === profile_sites_records_matter(array($mx))
	&& profile_sites_records_matter(array($mx)) === 'email sent to your domain may not reach your site', 'a receiving record stops receiving');
check(profile_sites_records_matter(array($srv, $spf, $mx, $sends, $sends)) === 'your site cannot send any email, email sent to your domain may not reach your site,'
	. ' email from your site may be treated as spam and other Joinery sites cannot reach yours directly', 'all of them, each once, the worst first',
	profile_sites_records_matter(array($srv, $spf, $mx, $sends, $sends)));

section('Backups wait for the owner\'s recovery key, and say so');
$status_was = $node->get('mgn_last_status_data');
$key_state = function (string $state, string $fpr) use ($node) {
	$node->set('mgn_last_status_data', json_encode($state === '' ? array() : array('backup_recovery_state' => $state)));
	$node->set('mgn_backup_recovery_fpr', $fpr);
	$node->save();
};
$key_state('', '');
check(!profile_sites_backups_wait($provision), 'a site nothing has looked at yet is not said to wait');
$key_state('unproven', str_repeat('ab', 32));
check(profile_sites_backups_wait($provision), 'a key set but never proven waits');
$key_state('proven', str_repeat('ab', 32));
check(!profile_sites_backups_wait($provision), 'a proven one does not');
$key_state('unconfigured', '');
check(profile_sites_backups_wait($provision), 'no key waits');
$provision->set('cvp_hosting_mode', 'customer');
$own_server = profile_sites_backups_wait($provision);
$provision->set('cvp_hosting_mode', 'operator');
check(!$own_server, 'a site on its owner\'s own server is not told of backups it may not have');
$node->set('mgn_last_status_data', $status_was);
$node->save();
$welcome = new ReflectionMethod('JobResultProcessor', 'build_hosted_welcome_email_body');
foreach (array('' => 'a domain we registered', $v4 => 'the buyer\'s own domain') as $ip => $what) {
	$body = (string)$welcome->invoke(null, $domain, 'Pat', 'https://plane.example.com/profile/server_manager', true, (string)$ip);
	check(!preg_match('/backups are (all )?(set up|running)|its server and offsite backups/', $body)
		&& strpos($body, 'they start once you make your recovery key') !== false, 'the welcome email for ' . $what . ' says when backups start, not that they run');
}

section('A switched-off site asks its buyer for no records');
$buyer = make_user('odpbuyer', 0);
$owner_before = (int)$provision->get('cvp_usr_user_id');
$provision->set('cvp_usr_user_id', (int)$buyer->key);
$provision->save();
SessionControl::get_instance()->set_api_user((int)$buyer->key);
$card = function () use ($provision): array {
	foreach (profile_sites_logic(array())->data['sites'] as $row) {
		if ((int)$row['id'] === (int)$provision->key) { return $row; }
	}
	return array();
};
$shown = $card();
check(!empty($shown['mail_records']) && $shown['suspended'] === null, 'while it runs, its missing records are listed',
	json_encode($shown['mail_records'] ?? null));
$hold = new HostedSuspension(NULL);
$hold->set('hsu_cvp_customer_cloud_provision_id', (int)$provision->key);
$hold->set('hsu_reason', 'Test of a suspended card');
$hold->save();
harness_register_row('hsu_hosted_suspensions', 'hsu_hosted_suspension_id', (int)$hold->key);
$shown = $card();
check($shown['suspended'] === 'Test of a suspended card' && $shown['mail_records'] === array() && $shown['dns_record'] === null
	&& $shown['dmarc_record'] === null && $shown['aaaa_record'] === null && $shown['dns_box'] === null
	&& $shown['mx_left_alone'] === null && $shown['dns_pending'] === false,
	'suspended, the card gives the reason and lists nothing to add (w54, 2026-12-22)', json_encode($shown));
$hold->set('hsu_unsuspend_time', gmdate('Y-m-d H:i:s'));
$hold->save();
check(!empty($card()['mail_records']), 'and lists them again once it runs');
$provision->set('cvp_usr_user_id', $owner_before);
$provision->save();

section('DMARC already published is left alone');
DnsResolver::setBackend(new FakeDnsBackend(array(
	'_dmarc.' . $domain . '|' . DNS_TXT => array(array('txt' => 'v=DMARC1; p=reject')),
)));
$plan = profile_sites_dns_plan($provision);
$types = array();
foreach ($plan ? $plan->getRecords() : array() as $r) {
	$types[] = $r->type;
}
$names = array();
foreach ($plan ? $plan->getRecords() : array() as $r) {
	$names[] = $r->name;
}
check(!in_array('_dmarc.' . $domain, $names, true) && count($types) === 6, 'no DMARC record in the plan', json_encode($names));

section('The optional IPv6 line shows while the name lacks it');
DnsResolver::setBackend(new FakeDnsBackend(array()));
$line = profile_sites_aaaa_record($provision);
check($line !== null && $line['type'] === 'AAAA' && $line['value'] === $v6, 'listed with the server\'s IPv6 address',
	json_encode($line));
DnsResolver::setBackend(new FakeDnsBackend(array(
	$domain . '|' . DNS_AAAA => array(array('ipv6' => $v6)),
)));
check(profile_sites_aaaa_record($provision) === null, 'gone once the name answers with it');

section('Nothing for a site that is not built, or not hosted by us');
$provision->set('cvp_status', 'booting');
check(profile_sites_dns_plan($provision) === null && profile_sites_aaaa_record($provision) === null,
	'a site still booting has no plan and no IPv6 line');
$provision->set('cvp_status', 'done');
$provision->set('cvp_hosting_mode', 'customer');
check(profile_sites_dns_plan($provision) === null, 'a site on the buyer\'s own cloud account is not ours to publish');
$provision->set('cvp_hosting_mode', 'operator');

section('A page may set the box\'s floor for the visitor\'s own domain');
$handle = new ReflectionMethod('DnsPublishBox', 'handle');
$params = $handle->getParameters();
check(count($params) === 4 && $params[3]->getName() === 'min_level' && $params[3]->isDefaultValueAvailable()
	&& $params[3]->getDefaultValue() === null, 'handle() takes min_level, defaulting to the config:write floor');
$consumer_src = (string)file_get_contents(PathHelper::getIncludePath('includes/oauth/consumers/DnsPublishConsumer.php'));
check(strpos($consumer_src, "\$payload['min_level']") !== false,
	'the sign-in callback holds the grant to the floor the flow carried');

section('A domain that already receives email elsewhere keeps its MX');
$mx_site = array(array('type' => 'MX', 'name' => $domain, 'value' => $domain, 'priority' => 10, 'note' => 'Routes inbound mail to this server.'));
$provision->set('cvp_site_dns_records', json_encode($mx_site));
$has_mx = function ($provision) {
	foreach (ProvisionBuyerDns::site_records_for_buyer($provision, array()) as $r) {
		if ($r['type'] === 'MX') { return true; }
	}
	return false;
};
DnsResolver::setBackend(new FakeDnsBackend(array()));
check($has_mx($provision) && ProvisionBuyerDns::mx_left_alone($provision) === null,
	'a domain with no mail records is offered the site\'s own');
DnsResolver::setBackend(new FakeDnsBackend(array(
	$domain . '|' . DNS_MX => array(array('target' => 'aspmx.l.google.com', 'pri' => 1), array('target' => 'alt1.aspmx.l.google.com', 'pri' => 5)),
)));
$left = ProvisionBuyerDns::mx_left_alone($provision);
check(!$has_mx($provision) && $left !== null && $left['hosts'] === array('aspmx.l.google.com', 'alt1.aspmx.l.google.com')
	&& $left['value'] === $domain, 'one that receives elsewhere is not: the record is held back, with where its email goes now',
	json_encode($left));
$plan_types = array();
$mx_plan = profile_sites_dns_plan($provision);
foreach ($mx_plan ? $mx_plan->toArray()['records'] : array() as $r) { $plan_types[] = strtoupper((string)($r['type'] ?? '')); }
check(count($plan_types) > 0 && !in_array('MX', $plan_types, true), 'and the publish box never writes it', json_encode($plan_types));
DnsResolver::setBackend(new FakeDnsBackend(array(
	$domain . '|' . DNS_MX => array(array('target' => $domain . '.', 'pri' => 10)),
)));
check(ProvisionBuyerDns::mx_left_alone($provision) === null && ProvisionBuyerDns::receives_elsewhere($domain, $domain) === array(),
	'a domain already pointing at the site is not elsewhere');

// The same guard on a hosted site's relay record.
$guard_src = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/logic/profile_sites_logic.php'));
check(strpos($guard_src, 'FleetService::site_inbound_records(') === false
	&& substr_count($guard_src, 'ProvisionBuyerDns::plane_inbound_records($provision)') === 2,
	'the buyer\'s list and publish box read the relay records through the guard, never straight from the fleet');
$provision->set('cvp_inbound_dns_state', null);
check(ProvisionBuyerDns::plane_inbound_records($provision) === array(), 'a site whose buyer adds no inbound records has none');

section('A Joinery Direct record behind Cloudflare');
$direct = array('type' => 'SRV', 'name' => DirectProtocol::SRV_PREFIX . $domain, 'value' => '0 5 443 www.' . $domain);
$serve = function (string $target, int $port = 443) use ($direct) {
	DnsResolver::setBackend(new FakeDnsBackend(array(
		$direct['name'] . '|' . DNS_SRV => array(array('target' => $target, 'port' => $port, 'pri' => 0, 'weight' => 5)),
	)));
};
$serve('_dc-srv.0bd1a8c73c02.' . $direct['name']);
check(profile_sites_record_in_place($direct), 'the record Cloudflare serves under its own name reads as in place');
$serve('www.' . $domain);
check(profile_sites_record_in_place($direct), 'and so does the record as asked for');
$serve('elsewhere.example.net');
check(!profile_sites_record_in_place($direct), 'another host is still to be added');
$serve('_dc-srv.0bd1a8c73c02.' . $direct['name'], 8443);
check(!profile_sites_record_in_place($direct), 'and so is another port');
DnsResolver::setBackend(null);

harness_finish();
