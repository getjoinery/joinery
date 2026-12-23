<?php
/** @joinery-test
 * name: mail_apps_route
 * tier: test-db
 * env: dev-only
 * needs: []
 */
/**
 * The route mail programs use is kept, not followed (specs/mail_apps_plugin.md
 * § Which route a deployment uses). With the root helper stood in for:
 *  - Allow records the route and the name; a site turned on before routes
 *    were recorded is read from its served name;
 *  - a changed mail host name, or a relay of this deployment's own added
 *    later, is an offer: nothing changes until the admin switches;
 *  - programs reaching this server directly under a relay that cannot pass
 *    them through is a warning (the address is public), with no switch;
 *  - KeepMailAppsReachable leaves a working route alone, follows a relay to a
 *    new address, re-points a gone relay route (direct, or off when nothing
 *    can carry it) with a notice, and leaves a relay that is only disabled;
 *  - a site in a container (its storage stood in for) connects programs to its
 *    web name on its host: Allow and Stop write the request, the host's answer
 *    is read back, a web name behind Cloudflare is refused, and the hourly
 *    task leaves it to the host.
 *
 *  - mail apps that were on when the compatibility check switched the plugin
 *    off come back once it is on again; off by a person, or stopped since,
 *    they stay off.
 *
 * On the test database, because a relay row here becomes the deployment's
 * active relay. The fake relays have no identity pin, so the fragment push
 * refuses at once and nothing leaves this machine.
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_test_mode();

$settings = Globalvars::get_instance();
$names = array('mail_apps_enabled', 'mail_apps_served_name', 'mail_apps_route', 'mail_apps_route_notice', 'mail_apps_put_back',
	'mailbox_public_ip', 'mailbox_mail_hostname');
$was = array();
foreach ($names as $name) {
	$was[$name] = (string)$settings->get_setting($name);
}
harness_defer(function () use ($was) {
	MailAppGateway::standInForHelper(null);
	foreach ($was as $name => $value) {
		Setting::put($name, $value);
	}
});

if (MailboxRelay::active() !== null) {
	harness_skip('the test database already has an active relay');
}

// The helper, stood in for: every call recorded; it keeps the files the real
// one keeps for the site (served, under which name, the relay addresses it
// was last told), and status names a certificate good for 60 days.
$calls = array();
$host = sys_get_temp_dir() . '/mail_apps_route_host_' . getmypid();
@mkdir($host . '/sites', 0700, true);
@mkdir($host . '/cache', 0700, true);
$site_files = $host . '/sites/' . MailAppGateway::siteName();
file_put_contents($site_files . '.json', "{}\n");
MailAppGateway::$host_sites_stand_in = $host . '/sites';
MailAppGateway::$chain_dir_stand_in = $host . '/cache';
harness_defer(function () use ($host) {
	MailAppGateway::$host_sites_stand_in = null;
	MailAppGateway::$chain_dir_stand_in = null;
	foreach (array_merge(glob($host . '/sites/*') ?: array(), glob($host . '/cache/*') ?: array()) as $f) { @unlink($f); }
	@rmdir($host . '/sites');
	@rmdir($host . '/cache');
	@rmdir($host);
});
$queued_off = false;   // an off root has not carried out yet: it does, before whatever is asked next
MailAppGateway::standInForHelper(function (array $args, ?string $stdin) use (&$calls, &$queued_off, $site_files) {
	$calls[] = $args;
	if ($queued_off) {
		@unlink($site_files . '.enabled');
		$queued_off = false;
	}
	switch ($args[0]) {
		case 'on':
			file_put_contents($site_files . '.mailhost', $args[2] . "\n");
			if (isset($args[3])) {
				file_put_contents($site_files . '.relay', str_replace(',', "\n", $args[3]) . "\n");
			} else {
				@unlink($site_files . '.relay');
			}
			touch($site_files . '.enabled');
			return array('code' => 0, 'output' => 'GATEWAY_ON');
		case 'off':
			@unlink($site_files . '.enabled');
			return array('code' => 0, 'output' => 'GATEWAY_OFF');
		case 'status':
			return array('code' => 0, 'output' => 'relay_cert_expires=' . (time() + 60 * 86400) . "\nGATEWAY_STATUS");
	}
	return array('code' => 2, 'output' => 'unexpected verb ' . $args[0]);
});
$verbs = function () use (&$calls) { return array_map(function ($c) { return implode(' ', $c); }, $calls); };

Setting::put('mail_apps_enabled', false);
Setting::put('mail_apps_served_name', '');
Setting::put('mail_apps_route', '');
Setting::put('mail_apps_route_notice', '');
Setting::put('mailbox_mail_hostname', 'mail.direct.example');
Setting::put('mailbox_public_ip', '203.0.113.9');

section('Off: nothing to keep');
check(MailAppGateway::routeState() === null, 'no route state while mail apps are off');
$kept = MailAppGateway::keepReachable();
check($kept['ok'] && $calls === array(), 'the hourly task does nothing with mail apps off');

section('Allow, direct: the route and name are recorded');
$on = MailAppGateway::allow();
check($on['ok'], 'allow succeeds: ' . $on['message']);
check((string)$settings->get_setting('mail_apps_route') === 'direct', 'route recorded: direct');
check((string)$settings->get_setting('mail_apps_served_name') === 'mail.direct.example', 'name recorded');
check(MailAppGateway::routeState() === null, 'matches the rule: no state');

section('A changed mail host name is an offer, and nothing moves');
Setting::put('mailbox_mail_hostname', 'mail2.direct.example');
$state = MailAppGateway::routeState();
check($state !== null && $state['state'] === 'offer' && $state['name'] === 'mail2.direct.example', 'offer to the new name');
$calls = array();
MailAppGateway::keepReachable();
check((string)$settings->get_setting('mail_apps_served_name') === 'mail.direct.example' && $calls === array(),
	'the hourly task keeps the old name and calls nothing');
Setting::put('mailbox_mail_hostname', 'mail.direct.example');

section('The record is held to what the host does');
// The helper turned the gateway off with nobody left to record it (a call
// root answered after its caller stopped waiting).
@unlink($site_files . '.enabled');
MailAppGateway::settle();
check(!$settings->get_setting('mail_apps_enabled') && (string)$settings->get_setting('mail_apps_route') === ''
	&& (string)$settings->get_setting('mail_apps_served_name') === '', 'host off, record on: recorded off');
// And the other way: on, directly, under the name in the helper's file.
touch($site_files . '.enabled');
MailAppGateway::settle();
check($settings->get_setting('mail_apps_enabled') && (string)$settings->get_setting('mail_apps_route') === 'direct'
	&& (string)$settings->get_setting('mail_apps_served_name') === 'mail.direct.example', 'host on, record off: recorded on, direct, by the served name');
file_put_contents($site_files . '.relay', "198.51.100.7\n2001:db8::7\n");
Setting::put('mail_apps_enabled', false);
MailAppGateway::settle();
check((string)$settings->get_setting('mail_apps_route') === 'relay', 'a host that lets relay addresses in is recorded as the relay route');
$state_now = MailAppGateway::hostState();
check($state_now !== null && $state_now['on'] && $state_now['relays'] === array('198.51.100.7', '2001:db8::7'),
	'hostState() reads the served mark, and each relay address, IPv4 and IPv6');
@unlink($site_files . '.relay');
Setting::put('mail_apps_route', 'direct');
$calls = array();
MailAppGateway::settle();
check($calls === array() && $settings->get_setting('mail_apps_enabled'), 'in step: settle() writes nothing and asks the helper nothing');
@unlink($site_files . '.json');
@unlink($site_files . '.enabled');
MailAppGateway::settle();
check((bool)$settings->get_setting('mail_apps_enabled'), 'a site the installer has not entered is left as recorded');
file_put_contents($site_files . '.json', "{}\n");
touch($site_files . '.enabled');

section('One change at a time, in the background');
$id = bin2hex(random_bytes(6));
check(MailAppGateway::chainRecord() === null, 'no record before the first change');
check(MailAppGateway::runChain('disallow', $id), 'the worker\'s job runs disallow');
$record = MailAppGateway::chainRecord();
check($record !== null && $record['id'] === $id && $record['action'] === 'disallow' && $record['state'] === 'done'
	&& $record['step'] === 'Turning the gateway off' && strpos($record['message'], 'Mail apps are off') !== false,
	'the record names the run, its last step and what it said', json_encode($record));
check(!$settings->get_setting('mail_apps_enabled') && !file_exists($site_files . '.enabled'), 'and mail apps are off, on the host and on record');
check(!MailAppGateway::chainUnderWay(), 'the lock is given back at the end');
check(!MailAppGateway::runChain('remove', $id) && !MailAppGateway::runChain('allow', 'not-an-id'), 'an action or id of another shape is not run');
// Another process holds the lock: a worker under way.
$lock_file = $host . '/cache/mail_apps_chain.lock';
$holder = proc_open(array(PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held\n"; fgets(STDIN);', $lock_file),
	array(0 => array('pipe', 'r'), 1 => array('pipe', 'w')), $holder_pipes);
fgets($holder_pipes[1]);
check(MailAppGateway::chainUnderWay(), 'a lock another process holds is seen');
$calls = array();
check(!MailAppGateway::runChain('allow', bin2hex(random_bytes(6))) && $calls === array(), 'a second worker finds it held and does nothing');
$kept = MailAppGateway::keepReachable();
check($kept['ok'] && $calls === array() && strpos($kept['message'], 'under way') !== false, 'the hourly task stands aside for it');
$started = MailAppGateway::startChain('allow');
check(!$started['ok'] && $started['done'] && strpos($started['message'], 'already under way') !== false, 'a button pressed meanwhile starts nothing');
touch($site_files . '.enabled');
MailAppGateway::settle();
check(!$settings->get_setting('mail_apps_enabled'), 'and the record is not rewritten under a change that is still going');
@unlink($site_files . '.enabled');
file_put_contents($host . '/cache/mail_apps_chain.json', json_encode(array('id' => 'aaaaaaaaaaaa', 'action' => 'allow', 'state' => 'running',
	'step' => 'Installing the certificate', 'message' => '', 'time' => time())));
check(MailAppGateway::chainRecord()['state'] === 'running', 'a record at running, with the lock held, is running');
fclose($holder_pipes[0]);
fclose($holder_pipes[1]);
proc_close($holder);
check(!MailAppGateway::chainUnderWay(), 'the lock ends with the process that held it');
$record = MailAppGateway::chainRecord();
check($record['state'] === 'stopped' && $record['step'] === 'Installing the certificate',
	'the same record with nobody holding the lock reads as stopped, at the step it reached');
check(!MailAppGateway::startChain('remove')['ok'], 'startChain() takes allow and disallow only');
$source = (string)file_get_contents(PathHelper::getIncludePath('plugins/mail_apps/includes/MailAppGateway.php'));
check(strpos($source, 'sudo -n') === false && strpos($source, "RootRequest::helper(basename(self::HELPER), \$args, (string)\$stdin, self::\$helper_wait)") !== false,
	'the class asks for the helper through root\'s request queue, and holds no sudo call');
$page_source = (string)file_get_contents(PathHelper::getIncludePath('plugins/mail_apps/admin/admin_mail_apps.php'));
$page_source = (string)substr($page_source, (int)strpos($page_source, '$session->set_return();'));   // the code, past the header's history
check(strpos($page_source, 'MailAppGateway::allow()') === false && strpos($page_source, 'MailAppGateway::disallow()') === false
	&& strpos($page_source, 'MailAppGateway::startChain(') !== false, 'the admin page starts a change in the background and never runs one itself');
$on = MailAppGateway::allow();
check($on['ok'] && (string)$settings->get_setting('mail_apps_route') === 'direct', 'back on, direct, for what follows');
$calls = array();

// A relay of this deployment's own, 3.12, with its name and address.
$relay = new MailboxRelay(NULL);
$relay->set('mrl_name', 'harnesstest route relay');
$relay->set('mrl_is_enabled', true);
$relay->set('mrl_mx_hostname', 'MX.Route.Example');
$relay->set('mrl_public_ip', '198.51.100.7');
$relay->set('mrl_last_health_json', json_encode(array('state' => 'ok', 'provisioned' => '3.12')));
$relay->save();
harness_register_row('mrl_mailbox_relays', 'mrl_mailbox_relay_id', intval($relay->key));
$set = function (array $fields) use ($relay) {
	$r = new MailboxRelay(intval($relay->key), TRUE);
	foreach ($fields as $k => $v) { $r->set($k, $v); }
	$r->save();
};

section('A relay of its own added later is an offer to switch');
$state = MailAppGateway::routeState();
check($state !== null && $state['state'] === 'offer' && $state['preferred'] === 'relay'
	&& $state['name'] === 'mx.route.example', 'offer the relay route, under the relay\'s name');
$calls = array();
MailAppGateway::keepReachable();
check((string)$settings->get_setting('mail_apps_route') === 'direct' && $calls === array(),
	'the hourly task leaves the direct route alone');

section('A relay that cannot pass programs through: the address is public');
$set(array('mrl_last_health_json' => json_encode(array('state' => 'ok', 'provisioned' => '3.10'))));
$state = MailAppGateway::routeState();
check($state !== null && $state['state'] === 'exposed' && strpos((string)$state['reason'], '3.12') !== false,
	'exposed, saying why the relay cannot carry them');
$set(array('mrl_last_health_json' => json_encode(array('state' => 'ok', 'provisioned' => '3.12'))));

section('Switch: on through the relay');
$calls = array();
$sw = MailAppGateway::allow();
check($sw['ok'], 'switch succeeds: ' . $sw['message']);
check(in_array('on ' . MailAppGateway::siteName() . ' mx.route.example 198.51.100.7', $verbs(), true),
	'the helper serves the relay\'s name, reachable from the relay\'s address');
check((string)$settings->get_setting('mail_apps_route') === 'relay'
	&& (string)$settings->get_setting('mail_apps_served_name') === 'mx.route.example', 'relay route and name recorded');
check(MailAppGateway::routeState() === null, 'matches the rule: no state');
check(strpos($sw['message'], 'has not taken the change') !== false, 'the push to the fake relay is refused, and said');

section('A site turned on before routes were recorded is read from its name');
Setting::put('mail_apps_route', '');
check(MailAppGateway::recordedRoute() === 'relay', 'served name is the relay\'s: relay');
Setting::put('mail_apps_route', 'relay');

section('The relay moves to a new address: followed');
$calls = array();
$kept = MailAppGateway::keepReachable();
check(!in_array('on ' . MailAppGateway::siteName() . ' mx.route.example 198.51.100.7', $verbs(), true),
	'unmoved: on is not run again');
$set(array('mrl_public_ip' => '198.51.100.8'));
check(MailAppGateway::relayAddressMoved(), 'the moved address is seen');
$calls = array();
$kept = MailAppGateway::keepReachable();
check($kept['ok'] && in_array('on ' . MailAppGateway::siteName() . ' mx.route.example 198.51.100.8', $verbs(), true),
	'the gateway is told the new address: ' . $kept['message']);
check(!MailAppGateway::relayAddressMoved(), 'and is in step afterwards');

section('A relay only disabled is not gone');
$set(array('mrl_is_enabled' => false));
check(MailAppGateway::routeState() === null, 'no state: programs wait for the relay, as mail does');
$calls = array();
MailAppGateway::keepReachable();
check((string)$settings->get_setting('mail_apps_route') === 'relay' && !in_array('off ' . MailAppGateway::siteName(), $verbs(), true),
	'the hourly task neither re-points nor turns off');
$set(array('mrl_is_enabled' => true));

section('A relay that is gone: re-pointed direct, with a notice');
$set(array('mrl_delete_time' => gmdate('Y-m-d H:i:s')));
$state = MailAppGateway::routeState();
check($state !== null && $state['state'] === 'gone', 'gone');
$kept = MailAppGateway::keepReachable();
check($kept['ok'] && (string)$settings->get_setting('mail_apps_route') === 'direct'
	&& (string)$settings->get_setting('mail_apps_served_name') === 'mail.direct.example', 're-pointed direct: ' . $kept['message']);
$notice = MailAppGateway::routeNotice();
check($notice !== null && strpos($notice['text'], 'mail.direct.example') !== false, 'the admin page is left a notice naming the new name');
MailAppGateway::dismissRouteNotice();
check(MailAppGateway::routeNotice() === null, 'dismissed');

section('A gone relay route with nothing to carry it: off, with a notice');
$set(array('mrl_delete_time' => null));
$sw = MailAppGateway::allow();
check($sw['ok'] && (string)$settings->get_setting('mail_apps_route') === 'relay', 'back on through the relay');
// The deployment now gets its mail through a shared slot under another name.
$set(array('mrl_is_hosted' => true, 'mrl_mx_hostname' => 't9.fleet.example'));
$state = MailAppGateway::routeState();
check($state !== null && $state['state'] === 'gone' && $state['preferred'] === null, 'gone, and the rule picks nothing');
$kept = MailAppGateway::keepReachable();
check(!$settings->get_setting('mail_apps_enabled') && (string)$settings->get_setting('mail_apps_route') === '',
	'mail apps turned off: ' . $kept['message']);
$notice = MailAppGateway::routeNotice();
check($notice !== null && strpos($notice['text'], 'turned off') !== false, 'the notice says they were turned off');

section('A site in a container asks its host, in its own storage');
$box = sys_get_temp_dir() . '/mail_apps_route_' . getmypid();
@mkdir($box, 0700, true);
harness_defer(function () use ($box) {
	MailAppGateway::standInForContainer(null);
	@unlink($box . '/request.json');
	@unlink($box . '/answer.json');
	@rmdir($box);
});
MailAppGateway::standInForContainer($box);
$web = strtolower(MailAppGateway::hostname());
check(MailAppGateway::mailHostname() === $web, 'programs connect to the web name, not the relay\'s (' . $web . ')');
check(MailAppGateway::behindCloudflare('dev.getjoinery.com') && !MailAppGateway::behindCloudflare('mailapps-walk.joinerytest.com'),
	'a name proxied by Cloudflare is told from one that points straight at a server');
if (MailAppGateway::behindCloudflare($web)) {
	check(strpos((string)MailAppGateway::cannotTurnOn(), 'name of their own') !== false,
		'a web name behind Cloudflare is refused, pointing at a mail name of the site\'s own',
		(string)MailAppGateway::cannotTurnOn());
}

section('A container site\'s own mail name (for a web name behind Cloudflare)');
$base = MailAppGateway::containerNameBase();
check($base !== '' && strpos($base, 'www.') !== 0, 'the names under the web name, www. dropped: ' . $base);
check(MailAppGateway::containerNameProblem('mail.' . $base) === null, 'a name under the web name is the site\'s');
check(MailAppGateway::containerNameProblem('mail.example.org') !== null, 'a name outside it is refused');
check(MailAppGateway::containerNameProblem('evil' . $base) !== null, '  even one that only ends with the same letters');
check(MailAppGateway::containerNameProblem('not a name') !== null, '  and anything that is not a host name');
check(strpos((string)MailAppGateway::containerNameProblem('<img src=x onerror=alert(1)>'), '<img') === false,
	'  without repeating what was typed (messages are shown unescaped)');
$set = MailAppGateway::setContainerMailName('Mail.' . strtoupper($base));
check($set['ok'] && MailAppGateway::containerMailName() === 'mail.' . $base && MailAppGateway::mailHostname() === 'mail.' . $base,
	'saved, programs then connect to it', $set['message']);
check(!MailAppGateway::setContainerMailName('mail.example.org')['ok'] && MailAppGateway::containerMailName() === 'mail.' . $base,
	'a refused name changes nothing');
check(MailAppGateway::setContainerMailName('')['ok'] && MailAppGateway::containerMailName() === null
	&& MailAppGateway::mailHostname() === $web, 'empty goes back to the web name');
check(MailAppGateway::setContainerMailName($web)['ok'] && MailAppGateway::containerMailName() === null,
	'  and so does the web name itself');
$calls = array();
$asked = MailAppGateway::turnOn();
$request = json_decode((string)@file_get_contents($box . '/request.json'), true);
check($asked['ok'] && $request === array('on' => true, 'name' => $web) && $calls === array(),
	'Allow writes the request, and runs no helper');
check(MailAppGateway::hostAnswer() === null, 'no answer before the host gives one');
file_put_contents($box . '/answer.json', json_encode(array('state' => 'failed', 'name' => $web, 'cert_expires' => null,
	'error' => 'Mail programs can only use the site\'s web name for now.', 'time' => 1760000000)));
$answer = MailAppGateway::hostAnswer();
check($answer !== null && $answer['state'] === 'failed' && strpos((string)$answer['error'], 'web name') !== false
	&& $answer['time'] === 1760000000, 'the host\'s answer is read back');
file_put_contents($box . '/answer.json', '{"state": "maybe"}');
check(MailAppGateway::hostAnswer() === null, 'an answer in no known state is no answer');
$off = MailAppGateway::turnOff();
check($off['ok'] && json_decode((string)file_get_contents($box . '/request.json'), true) === array('on' => false),
	'Stop writes the off request');
Setting::put('mail_apps_enabled', true);
Setting::put('mail_apps_served_name', $web);
Setting::put('mail_apps_route', 'direct');
check(MailAppGateway::routeState() === null, 'no public-address warning in a container, relay or not: its host\'s address is public anyway',
	json_encode(MailAppGateway::routeState()));
check(MailAppGateway::relay() === null || MailAppGateway::preferredRoute() !== MailAppGateway::ROUTE_RELAY,
	'  and with a relay present, a container never prefers it: its programs reach its own host (B176)',
	(string)MailAppGateway::preferredRoute());
check(MailAppGateway::checkAddress() === $web, 'the checks dial the served name, the host, not the container\'s own loopback');
$kept = MailAppGateway::keepReachable();
check($kept['ok'] && $calls === array(), 'the hourly task leaves a container to its host');
file_put_contents($box . '/answer.json', '{"state": "off"}');
$gone = MailAppGateway::withdrawFromHost();
check($gone['ok'] && !file_exists($box . '/request.json') && !file_exists($box . '/answer.json'),
	'uninstall takes the request and the answer away, so the host forgets the site (not only stops serving it)');
check(MailAppGateway::withdrawFromHost()['ok'], '  and a second time is still fine');

section('Switched off by the compatibility check, a container\'s mail apps come back too');
require_once(PathHelper::getIncludePath('plugins/mail_apps/deactivate.php'));
require_once(PathHelper::getIncludePath('plugins/mail_apps/activate.php'));
$put_back = function () use ($settings) { return (string)$settings->get_setting('mail_apps_put_back'); };
$is_on = function () use ($settings) { return (bool)$settings->get_setting('mail_apps_enabled'); };
Setting::put('mail_apps_route_notice', '');
mail_apps_deactivate(true);
check(!$is_on() && json_decode((string)@file_get_contents($box . '/request.json'), true) === array('on' => false), 'off, and the host is asked to stop');
$kept = MailAppGateway::keepReachable();
$request = json_decode((string)@file_get_contents($box . '/request.json'), true);
if (MailAppGateway::cannotTurnOn() === null) {
	check($is_on() && $request === array('on' => true, 'name' => $web) && $put_back() === '', 'the hourly task asks the host again: ' . $kept['message']);
} else {
	check(!$kept['ok'] && !$is_on() && $put_back() === $web, 'a web name behind Cloudflare is refused, and tried again next hour: ' . $kept['message']);
}
MailAppGateway::standInForContainer(null);

section('Switched off by the compatibility check, and back');
foreach (new MultiMailboxRelay(array('deleted' => false)) as $gone_relay) { $gone_relay->soft_delete(); }
Setting::put('mail_apps_put_back', '');
Setting::put('mail_apps_route_notice', '');
$on = MailAppGateway::allow();
check($on['ok'] && MailAppGateway::servedName() === 'mail.direct.example', 'on, directly: ' . $on['message']);
$upkeep = (new MultiScheduledTask(array('task_class' => 'KeepMailAppsReachable', 'deleted' => false)))->first();
if ($upkeep === null) {
	$upkeep = new ScheduledTask(null);
	$upkeep->set('sct_name', 'Keep mail apps reachable');
	$upkeep->set('sct_task_class', 'KeepMailAppsReachable');
	$upkeep->set('sct_plugin_name', 'mail_apps');
	$upkeep->set('sct_frequency', 'hourly');
	$upkeep->set('sct_is_active', false);
	$upkeep->save();
	harness_defer(function () use ($upkeep) { $upkeep->permanent_delete(); });
}
$ran_now = function () use ($upkeep) {
	$row = new ScheduledTask($upkeep->key, true);
	$row->set('sct_last_run_time', gmdate('Y-m-d H:i:s'));
	$row->save();
};
$last_run = function () use ($upkeep) { return (new ScheduledTask($upkeep->key, true))->get('sct_last_run_time'); };
$ran_now();
mail_apps_deactivate(true);
check(!$is_on() && !file_exists($site_files . '.enabled') && $put_back() === 'mail.direct.example', 'off on the host and on record, and the name programs used is kept');
mail_apps_deactivate(true);
check($put_back() === 'mail.direct.example', 'a second switch-off before they came back keeps it');
mail_apps_activate();
check($last_run() === null, 'the plugin back on: the hourly task is due at once');
$calls = array();
$kept = MailAppGateway::keepReachable();
check($kept['ok'] && $is_on() && file_exists($site_files . '.enabled') && $put_back() === '', 'and turns them on again: ' . $kept['message'], json_encode($verbs()));
check(MailAppGateway::routeNotice() === null, 'under the same name, so there is nothing for members to change');
$ran_now();
mail_apps_activate();
check($last_run() !== null, 'an ordinary switch-on moves no task');

mail_apps_deactivate(true);
Setting::put('mailbox_mail_hostname', 'mail2.direct.example');
MailAppGateway::keepReachable();
$notice = MailAppGateway::routeNotice();
check($is_on() && $notice !== null && strpos($notice['text'], 'mail2.direct.example') !== false, 'another name than before: on, with a notice that members must change it', json_encode($notice));
Setting::put('mailbox_mail_hostname', 'mail.direct.example');

mail_apps_deactivate(true);
$stop = MailAppGateway::runChain('disallow', bin2hex(random_bytes(6)));
$calls = array();
MailAppGateway::keepReachable();
check($stop && $put_back() === '' && !$is_on() && $calls === array(), 'told to leave them off, the hourly task does');

MailAppGateway::allow();
mail_apps_deactivate(false);
mail_apps_activate();
$calls = array();
MailAppGateway::keepReachable();
check($put_back() === '' && !$is_on() && $calls === array(), 'switched off by a person, they stay off when the plugin is back on');
mail_apps_deactivate(true);
check($put_back() === '', 'and a check that finds them off remembers nothing');

// During an upgrade the off waits in root's queue until the upgrade is over: the host still serves the site when
// the plugin comes back, and stops just after.
Setting::put('mail_apps_put_back', 'mail.direct.example');
touch($site_files . '.enabled');
MailAppGateway::settle();
check($is_on() && $put_back() === 'mail.direct.example', 'a host still on is recorded as on, and what is to be put back stays');
$queued_off = true;
$calls = array();
$kept = MailAppGateway::keepReachable();
check($verbs() === array('on ' . MailAppGateway::siteName() . ' mail.direct.example') && $put_back() === '', 'the hourly task asks for on all the same, behind the off: '
	. $kept['message'], json_encode($verbs()));
MailAppGateway::keepReachable();
check($is_on() && file_exists($site_files . '.enabled'), 'so they are on after the late off, an hour later too');

// A refusal keeps the record.
MailAppGateway::disallow();
Setting::put('mail_apps_put_back', 'mail.direct.example');
Setting::put('mailbox_mail_hostname', '');
$kept = MailAppGateway::keepReachable();
if (MailAppGateway::cannotTurnOn() !== null) {
	check(!$kept['ok'] && $put_back() === 'mail.direct.example', 'one that cannot be turned on yet is said and tried again next hour: ' . $kept['message']);
}

harness_finish();
