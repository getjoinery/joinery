<?php
/** @joinery-test
 * name: hosted_late_return
 * tier: db
 * env: any
 * needs: []
 */
/**
 * Bringing a held Starter site back after a late payment
 * (specs/hosting_paid_launch.md O3, HostedLateReturn).
 *
 *  - **Refused** until a subscription pays for it, and while it is suspended.
 *  - **Its own line active again**: the container is asked to start, and
 *    nothing else changes until its host answers that it runs; then the
 *    hosting row is subscribed with every date and the removal mark cleared,
 *    backups follow the fleet's defaults and uptime checks are on. A start
 *    that did not take changes nothing, and Bring back is offered again.
 *  - **Its own line cancelled, a new one bought**: the site moves to the one
 *    active subscription to the same product that no other site is on.
 *  - **Before the end of grace stops anything, and before the backups are
 *    pruned, the paying line is read again**: a site whose subscription pays is
 *    neither stopped nor pruned, whatever signal never came. Unpaid, ended,
 *    refunded, unknown and missing are not paying.
 *  - **An ending whose announcement was lost starts the wind-down on the next
 *    pass** (B512), once. A line that is past due, set to end later, or
 *    replaced by a plan change does not start it there.
 *  - **A subscription PayPal suspends winds the site down as a cancelled one
 *    does**, no sooner, and the site runs on once PayPal takes it up again.
 *  - **A site whose buyer changed plan follows the newer line** (B553): the row
 *    moves to it on the next pass, its payments and its end wind the site down,
 *    and whatever cancels or refuses for the site's billing asks that line.
 *  - **A server deleted by hand at the provider counts as shut down**, only
 *    when the account on record answers and does not list it; its backups are
 *    then kept at least the days that normally follow a shutdown. The cloud is
 *    a stand-in.
 *  - **A second grace period stops the site again**: only a stop asked for
 *    since it began counts.
 *
 * Every row is made inside one transaction and rolled back.
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
// Its order-origin sites model getjoinery, which polls its own store, so
// their order lines are this site's (CustomerCloudProvision::polls_own_store).
harness_set_setting_mem('server_manager_getjoinery_api_url', LibraryFunctions::get_absolute_url('/api/v1'));

$db = DbConnector::get_instance()->get_db_link();
$db->beginTransaction();
$t = substr(bin2hex(random_bytes(4)), 0, 8);
$buyer = 990000 + random_int(0, 9999);

$host_node = new ManagedNode(NULL);
foreach (array('mgn_name' => harness_fixture_name('hlr host ' . $t), 'mgn_slug' => 'harnesstest-hlr-host-' . $t, 'mgn_host' => '192.0.2.80',
	'mgn_ssh_user' => 'root', 'mgn_agent_public_key' => base64_encode(str_repeat("\x31", 32))) as $k => $v) { $host_node->set($k, $v); }
$host_node->save();
$host = new ManagedHost(NULL);
$host->set('mgh_slug', 'harnesstest-hlr-' . $t);
$host->set('mgh_name', harness_fixture_name('hlr ' . $t));
$host->set('mgh_host', '192.0.2.80');
$host->set('mgh_mgn_managed_node_id', $host_node->key);
$host->prepare();
$host->save();
$node = new ManagedNode(NULL);
foreach (array('mgn_name' => harness_fixture_name('hlr ' . $t), 'mgn_slug' => 'harnesstest-hlr-' . $t, 'mgn_host' => '192.0.2.80',
	'mgn_ssh_user' => 'root', 'mgn_container_name' => 'hlr' . $t, 'mgn_mgh_managed_host_id' => $host->key,
	'mgn_uptime_enabled' => false, 'mgn_backup_policy' => json_encode(array('enabled' => false))) as $k => $v) { $node->set($k, $v); }
$node->save();
$node->load();

$product = new Product(NULL);
$product->set('pro_name', 'HLR Starter ' . $t);
$product->set('pro_link', 'hlr-starter-' . $t);
$product->save();
$line = function ($status, $cancelled = false) use ($product, $buyer) {
	$o = new Order(NULL);
	$o->set('ord_usr_user_id', $buyer);
	$o->set('ord_status', Order::STATUS_PAID);
	$o->set('ord_total_cost', 4.99);
	$o->save();
	$i = new OrderItem(NULL);
	$i->set('odi_ord_order_id', $o->key);
	$i->set('odi_usr_user_id', $buyer);
	$i->set('odi_pro_product_id', $product->key);
	$i->set('odi_price', 4.99);
	$i->set('odi_status', OrderItem::STATUS_PAID);
	$i->set('odi_is_subscription', true);
	$i->set('odi_subscription_status', $status);
	if ($cancelled) { $i->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s')); }
	$i->save();
	$i->load();
	return $i;
};
$own = $line('past_due');

$provision = new CustomerCloudProvision(NULL);
foreach (array('cvp_origin' => 'order', 'cvp_external_order_item_id' => (int)$own->key, 'cvp_usr_user_id' => $buyer,
	'cvp_domain' => 'hlr' . $t . '.example.com', 'cvp_slug' => 'hlr' . $t, 'cvp_hosting_mode' => 'operator',
	'cvp_landing' => 'container', 'cvp_status' => 'done', 'cvp_mgn_managed_node_id' => $node->key,
	'cvp_mgh_managed_host_id' => $host->key) as $k => $v) { $provision->set($k, $v); }
$provision->save();
$provision->load();
$trial = new HostedTrial(NULL);
foreach (array('htr_cvp_customer_cloud_provision_id' => (int)$provision->key, 'htr_state' => HostedTrial::STATE_SHUTDOWN,
	'htr_payment_failed_time' => gmdate('Y-m-d H:i:s', time() - 40 * 86400), 'htr_shutdown_time' => gmdate('Y-m-d H:i:s', time() - 10 * 86400),
	'htr_shelf_ends_time' => gmdate('Y-m-d H:i:s', time() + 50 * 86400), 'htr_remove_ready_time' => gmdate('Y-m-d H:i:s')) as $k => $v) { $trial->set($k, $v); }
$trial->prepare();
$trial->save();
$trial->load();

section('Refused until a subscription pays for it, while suspended, and while its removal runs');
check(strpos(HostedLateReturn::refusal($node), 'No active subscription') !== false, 'its own line still past_due: refused');
$own->set('odi_subscription_status', 'active');
$own->save();
$sus = new HostedSuspension(NULL);
$sus->set('hsu_cvp_customer_cloud_provision_id', (int)$provision->key);
$sus->set('hsu_reason', 'harness');
$sus->save();
check(strpos(HostedLateReturn::refusal($node), 'Unsuspend') !== false, 'suspended: refused, naming Unsuspend');
$sus->set('hsu_unsuspend_time', gmdate('Y-m-d H:i:s'));
$sus->save();
$rm = new ManagementJob(NULL);
$rm->set('mjb_mgn_managed_node_id', (int)$host_node->key);
$rm->set('mjb_job_type', 'decommission_node');
$rm->set('mjb_commands', '[]');
$rm->set('mjb_status', 'pending');
$rm->set('mjb_parameters', json_encode(array('victim_node_id' => (int)$node->key)));
$rm->save();
check(strpos(HostedLateReturn::refusal($node), 'removal is under way') !== false, 'a removal pending on its host: refused');
$rm->set('mjb_status', 'cancelled');
$rm->save();
check(HostedLateReturn::refusal($node) === '', 'its own line active again: offered');

section('Brought back on its own line: the row changes only once its host has started it');
$started = array();
$steps = HostedLateReturn::bring_back($node, 1, function ($h, $name) use (&$started) { $started[] = array((int)$h->key, $name); });
$trial->load(); $node->load();
check($started === array(array((int)$host_node->key, 'hlr' . $t)), 'its host is asked to start its container', json_encode($started));
check((string)$trial->get('htr_state') === HostedTrial::STATE_SHUTDOWN && !$node->get('mgn_uptime_enabled'),
	'nothing else changes yet: still shut down, uptime still off');
$fake_job = function ($status, $result) use ($host_node, $provision) {
	$j = new ManagementJob(NULL);
	$j->set('mjb_mgn_managed_node_id', (int)$host_node->key);
	$j->set('mjb_job_type', 'hold_container');
	$j->set('mjb_commands', '[]');
	$j->set('mjb_status', $status);
	$j->set('mjb_parameters', json_encode(array('provision_id' => (int)$provision->key, 'late_return' => '1')));
	if ($result !== null) { $j->set('mjb_result', json_encode($result)); }
	$j->save();
	return $j;
};
$j1 = $fake_job('running', null);
check(strpos(HostedLateReturn::refusal($node), 'starting it already') !== false, 'while the start waits, Bring back is not offered again');
check(HostedLateReturn::settle($provision, $trial) === 0, 'and the watch changes nothing');
check(!JobCommandBuilder::decommission_is_held($node), 'nor is it offered for removal while its host starts it');
$trial->set('htr_shelf_ends_time', gmdate('Y-m-d H:i:s', time() - 60));
$trial->save();
$watch = new HostedTrialWatch();
$wm = new ReflectionMethod('HostedTrialWatch', 'watch');
$ran = $wm->invoke($watch, $provision);
$trial->load();
check($ran === 0 && trim((string)$trial->get('htr_shelf_ends_time')) !== '',
	'and its backups are not pruned while its host starts it, though its backup date has passed');
$j1->set('mjb_status', 'completed');
$j1->set('mjb_result', json_encode(array('action' => 'start', 'done' => false)));
$j1->save();
check(HostedLateReturn::settle($provision, $trial) === 0 && HostedLateReturn::start_outcome($provision) === false
	&& HostedLateReturn::refusal($node) === '', 'a start that did not take changes nothing, and Bring back is offered again');
$fake_job('completed', array('action' => 'start', 'done' => true));
check(HostedLateReturn::settle($provision, $trial) === 1, 'once the host says it runs, the watch settles it');
$trial->load(); $node->load();
check((string)$trial->get('htr_state') === HostedTrial::STATE_SUBSCRIBED && $trial->get('htr_remove_ready_time') === null
	&& $trial->get('htr_shelf_ends_time') === null && $trial->get('htr_grace_ends_time') === null,
	'its hosting is subscribed, every date and the removal mark cleared');
check($node->get('mgn_backup_policy') === null && (bool)$node->get('mgn_uptime_enabled'),
	'backups follow the fleet\'s defaults again and uptime checks are on');
$why = '';
try { HostedLateReturn::bring_back($node, 1, function () {}); } catch (DisplayableUserException $e) { $why = $e->getMessage(); }
check(strpos($why, 'not shut down') !== false, 'asked again, it refuses: nothing to bring back', $why);

section('Its own line cancelled, a new one bought: it moves to the new line');
$trial->set('htr_state', HostedTrial::STATE_SHUTDOWN);
$trial->set('htr_shutdown_time', gmdate('Y-m-d H:i:s', time() + 5));
$trial->save();
check(HostedLateReturn::settle($provision, $trial) === 0, 'a start from before this shutdown says nothing about it');
$own->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s'));
$own->set('odi_subscription_status', 'canceled');
$own->save();
$fresh = $line('active');
$second = $line('active');
check(strpos(HostedLateReturn::refusal($node), 'No active subscription') !== false,
	'two candidate lines: refused rather than guessing');
$second->set('odi_subscription_cancelled_time', gmdate('Y-m-d H:i:s'));
$second->save();
check(HostedLateReturn::refusal($node) === '', 'one candidate line: offered');
$steps = HostedLateReturn::bring_back($node, 1, function () {});
$provision->load(); $trial->load();
check((int)$provision->get('cvp_external_order_item_id') === (int)$fresh->key && (int)$trial->get('htr_external_order_item_id') === (int)$fresh->key,
	'the site and its hosting row now name the new line', json_encode($steps));

section('The end of grace asks the paying line again before it stops anything');
$host_node->set('mgn_agent_primitives', 'hold_container');
$host_node->set('mgn_agent_version', AgentVocabulary::FLOOR);
$host_node->save();
$seq = 0;
$site = function ($line_row, array $trial_fields, $container = true) use (&$seq, $t, $buyer, $host) {
	$name = 'hlr' . $t . 'g' . (++$seq);
	$n = new ManagedNode(NULL);
	foreach (array('mgn_name' => harness_fixture_name($name), 'mgn_slug' => 'harnesstest-' . $name, 'mgn_host' => '192.0.2.80',
		'mgn_ssh_user' => 'root', 'mgn_uptime_enabled' => true)
		+ ($container ? array('mgn_container_name' => $name, 'mgn_mgh_managed_host_id' => $host->key) : array()) as $k => $v) { $n->set($k, $v); }
	$n->save();
	$p = new CustomerCloudProvision(NULL);
	foreach (array('cvp_origin' => 'order', 'cvp_external_order_item_id' => (int)$line_row->key, 'cvp_usr_user_id' => $buyer,
		'cvp_domain' => $name . '.example.com', 'cvp_slug' => $name, 'cvp_hosting_mode' => 'operator', 'cvp_status' => 'done',
		'cvp_mgn_managed_node_id' => $n->key)
		+ ($container ? array('cvp_landing' => 'container', 'cvp_mgh_managed_host_id' => $host->key) : array()) as $k => $v) { $p->set($k, $v); }
	$p->save();
	$p->load();
	$h = new HostedTrial(NULL);
	foreach ($trial_fields + array('htr_cvp_customer_cloud_provision_id' => (int)$p->key, 'htr_state' => HostedTrial::STATE_GRACE,
		'htr_external_order_item_id' => (int)$line_row->key,
		'htr_payment_failed_time' => gmdate('Y-m-d H:i:s', time() - 31 * 86400),
		'htr_grace_ends_time' => gmdate('Y-m-d H:i:s', time() - 3600),
		'htr_shelf_ends_time' => gmdate('Y-m-d H:i:s', time() + 59 * 86400)) as $k => $v) { $h->set($k, $v); }
	$h->prepare();
	$h->save();
	$h->load();
	return array($p, $h);
};
$holds = function ($p) use ($db) {
	$q = $db->prepare("SELECT mjb_management_job_id FROM mjb_management_jobs WHERE mjb_job_type = 'hold_container'
		AND mjb_parameters->>'provision_id' = ? AND mjb_parameters->>'grace_end' = '1' ORDER BY 1");
	$q->execute(array((string)(int)$p->key));
	return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
};
$watch = new HostedTrialWatch();
$shut = new ReflectionMethod('HostedTrialWatch', 'shut_down_if_due');
$prune = new ReflectionMethod('HostedTrialWatch', 'prune_shelf_if_due');
$problems = new ReflectionProperty('HostedTrialWatch', 'errors');

foreach (array('Starter' => true, 'Managed' => false) as $plan => $container) {
	list($p, $h) = $site($line('active'), array(), $container);
	$did = $shut->invoke($watch, $p, $h);
	$h->load();
	check($did === 1 && (string)$h->get('htr_state') === HostedTrial::STATE_SUBSCRIBED && $h->get('htr_grace_ends_time') === null
		&& $h->get('htr_shelf_ends_time') === null && $h->get('htr_payment_failed_time') === null && !$holds($p),
		$plan . ': its subscription pays, so its grace is cleared and nothing is stopped', (string)$h->get('htr_state'));
}
list($p, $h) = $site($line('past_due'), array());
check($shut->invoke($watch, $p, $h) === 0 && count($holds($p)) === 1, 'one that is past due is stopped',
	implode(' ', $problems->getValue($watch)));

section('Only a subscription that runs and is not behind is paying');
$pays = function (array $fields, $gone = false) use ($line, $site) {
	$l = $gone ? (object)array('key' => 2000000000 + random_int(0, 99999)) : $line('active');
	if (!$gone) {
		foreach ($fields as $k => $v) { $l->set($k, $v); }
		$l->save();
	}
	list(, $h) = $site($l, array());
	return HostedTrialSignals::clear_if_paid($h);
};
$ago = function ($days) { return gmdate('Y-m-d H:i:s', time() - $days * 86400); };
foreach (array('unpaid', 'past_due', 'incomplete', 'canceled', 'paused', '') as $status) {
	check($pays(array('odi_subscription_status' => $status)) === false, ($status ?: 'no status') . ' is not paying');
}
check($pays(array('odi_subscription_cancelled_time' => $ago(1))) === false, 'ended is not paying, whatever the status says');
check($pays(array('odi_is_subscription' => false)) === false, 'nor is a line that is no subscription');
check($pays(array(), true) === false, 'nor is a line that is gone');
check($pays(array('odi_refund_amount' => 4.99, 'odi_refund_time' => $ago(2))) === false, 'nor is one refunded whole since the payment failed');
check($pays(array('odi_refund_amount' => 4.99)) === false, 'nor one refunded whole on a day nobody recorded');
check($pays(array('odi_refund_amount' => 4.99, 'odi_refund_time' => $ago(200))) === true, 'an earlier month refunded says nothing of this one');
check($pays(array('odi_refund_amount' => 1.00, 'odi_refund_time' => $ago(2))) === true, 'nor does a part given back');
check($pays(array('odi_subscription_cancel_at_period_end' => true, 'odi_subscription_cancelled_time' => gmdate('Y-m-d H:i:s', time() + 9 * 86400))) === true,
	'one set to end on a day to come is paid until then');

section('An ending nobody announced starts the wind-down on the next pass');
$pass = new ReflectionMethod('HostedTrialWatch', 'watch');
$dates = array('htr_state', 'htr_payment_failed_time', 'htr_grace_ends_time', 'htr_shelf_ends_time');
/** A running site on $line_row (its plan row's state $state), after one pass: [its plan row, the provision]. */
$passed = function ($line_row, string $state = HostedTrial::STATE_SUBSCRIBED) use ($site, $watch, $pass) {
	list($p, $h) = $site($line_row, array('htr_state' => $state, 'htr_payment_failed_time' => null, 'htr_grace_ends_time' => null,
		'htr_shelf_ends_time' => null, 'htr_trial_ends_time' => $state === HostedTrial::STATE_TRIAL ? gmdate('Y-m-d H:i:s', time() + 86400) : null), false);
	$pass->invoke($watch, $p);
	$h->load();
	return array($h, $p);
};
foreach (array('canceled' => HostedTrial::STATE_SUBSCRIBED, 'expired' => HostedTrial::STATE_SUBSCRIBED, 'suspended' => HostedTrial::STATE_SUBSCRIBED, 'cancelled' => HostedTrial::STATE_TRIAL) as $status => $state) {
	list($h, $p) = $passed($line($status, true), $state);
	$left = strtotime($h->get('htr_grace_ends_time') . ' UTC') - time();
	check((string)$h->get('htr_state') === HostedTrial::STATE_GRACE && abs($left - HostedTrialSignals::grace_days() * 86400) < 300,
		"$status, on a row that is $state: its grace starts, the whole of it from this pass", $h->get('htr_state') . ' ' . $h->get('htr_grace_ends_time'));
}
$was = array_map(function ($c) use ($h) { return (string)$h->get($c); }, $dates);
$db->prepare("UPDATE htr_hosted_trials SET htr_payment_failed_time = htr_payment_failed_time - interval '3 days',
	htr_grace_ends_time = htr_grace_ends_time - interval '3 days' WHERE htr_hosted_trial_id = ?")->execute(array((int)$h->key));
$h->load();
$was = array_map(function ($c) use ($h) { return (string)$h->get($c); }, $dates);
$pass->invoke($watch, $p);
HostedTrialSignals::handle_signal('subscription.cancelled', array('order_item_id' => (int)$h->get('htr_external_order_item_id')));
$h->load();
$is = array_map(function ($c) use ($h) { return (string)$h->get($c); }, $dates);
check($is === $was, 'neither the next pass nor the announcement coming after all starts it again: the same dates stand', json_encode(array($was, $is)));

$bus = new ReflectionProperty('SignalBus', 'subscribers_cache');
$bus->setValue(null, array('hosted_trial' => array('class' => 'HostedTrialSignals', 'method' => 'handle_signal',
	'signals' => array('subscription.payment_failed', 'subscription.payment_recovered', 'subscription.cancelled'))));
/** $l is over in the state $status, as its provider's event records it. */
$ends = function (OrderItem $l, string $status) {
	$l->set('odi_subscription_status', $status);
	$l->subscription_ends_by_now();
	if ($l->save_ended()) { $l->tell_ended(); }
};
$left = array();
foreach (array('canceled', 'suspended') as $status) {
	$l = $line('active');
	list($h, $p) = $passed($l);
	$ends($l, $status);
	$h->load();
	$left[$status] = array((string)$h->get('htr_state'), (int)round((strtotime($h->get('htr_grace_ends_time') . ' UTC') - time()) / 3600));
}
check($left['suspended'] === $left['canceled'] && $left['suspended'] === array(HostedTrial::STATE_GRACE, HostedTrialSignals::grace_days() * 24),
	'a subscription PayPal suspends leaves its site the same days as one cancelled', json_encode($left));
$l = $line('active');
list($h, $p) = $passed($l);
$l->set('odi_subscription_status', 'past_due');
$l->save();
HostedTrialSignals::handle_signal('subscription.payment_failed', array('order_item_id' => (int)$l->key));
$db->prepare("UPDATE htr_hosted_trials SET htr_payment_failed_time = htr_payment_failed_time - interval '3 days',
	htr_grace_ends_time = htr_grace_ends_time - interval '3 days' WHERE htr_hosted_trial_id = ?")->execute(array((int)$h->key));
$h->load();
$was = array_map(function ($c) use ($h) { return (string)$h->get($c); }, $dates);
$ends($l, 'suspended');
$held = (new ManagedNode((int)$p->get('cvp_mgn_managed_node_id'), TRUE))->hosting_billing_refusal();
check(!$p->order_closed() && strpos($held, 'only suspended at PayPal') !== false,
	'suspended is not cancelled: its order is not closed, and its site is not removed before the subscription is cancelled', $held);
$pass->invoke($watch, $p);
$h->load();
check(array_map(function ($c) use ($h) { return (string)$h->get($c); }, $dates) === $was, 'after a failed payment the days already running stand', json_encode($was));
$l->load();
$l->set('odi_subscription_status', 'active');
$l->save_provider_state();
$pass->invoke($watch, $p);
$h->load();
check((string)$h->get('htr_state') === HostedTrial::STATE_SUBSCRIBED && !$h->get('htr_grace_ends_time') && !$p->order_closed(),
	'and the site runs on once PayPal takes the subscription up again', (string)$h->get('htr_state'));
$bus->setValue(null, null);

foreach (array('past_due', 'unpaid', 'active', 'paused', '') as $status) {
	list($h) = $passed($line($status));
	check((string)$h->get('htr_state') === HostedTrial::STATE_SUBSCRIBED && !$h->get('htr_grace_ends_time'),
		($status ?: 'no status') . ': the site runs on', (string)$h->get('htr_state'));
}
foreach (array('set to end on a later day' => 9, 'an end day passed, with nothing yet from the payment provider' => -1) as $what => $days) {
	$l = $line('active');
	$l->set('odi_subscription_cancel_at_period_end', true);
	$l->set('odi_subscription_cancelled_time', $ago(-$days));
	$l->save();
	list($h, $p) = $passed($l);
	check((string)$h->get('htr_state') === HostedTrial::STATE_SUBSCRIBED, $what . ': the site runs on', (string)$h->get('htr_state'));
	$h->permanent_delete();
	$pass->invoke($watch, $p);
	$opened = HostedTrial::for_provision($p->key);
	check($opened && (string)$opened->get('htr_state') !== HostedTrial::STATE_GRACE, 'and a row that opens on it opens running',
		$opened ? (string)$opened->get('htr_state') : 'no row');
}
foreach (array(HostedTrial::STATE_TRANSFERRED, HostedTrial::STATE_SHUTDOWN) as $state) {
	list($h) = $passed($line('canceled', true), $state);
	check((string)$h->get('htr_state') === $state && !$h->get('htr_grace_ends_time'), "a row that is $state is left", (string)$h->get('htr_state'));
}
// Hosting sold with a tier, moved to another plan: the change ends the old line and its subscription pays on.
$tier = new SubscriptionTier(NULL);
foreach (array('sbt_name' => 'hlr_' . $t, 'sbt_display_name' => 'HLR', 'sbt_tier_level' => 9300, 'sbt_is_active' => true) as $k => $v) { $tier->set($k, $v); }
$tier->save();
$product->set('pro_sbt_subscription_tier_id', $tier->key);
$product->save();
$old_plan = $line('canceled', true);
$new_plan = $line('active');
foreach (array($old_plan, $new_plan) as $l) {
	$l->set('odi_stripe_subscription_id', 'sub_hlr_' . $t);
	$l->save();
}
list($h, $changed_site) = $passed($old_plan);
check((string)$h->get('htr_state') === HostedTrial::STATE_SUBSCRIBED, 'a line a plan change replaced, whose subscription pays on: the site runs on', (string)$h->get('htr_state'));
// The site itself follows its buyer to the newer line.
check((int)$h->get('htr_external_order_item_id') === (int)$new_plan->key && (int)$changed_site->get('cvp_external_order_item_id') === (int)$old_plan->key,
	'its plan row names the newer line from that pass on, and its order stays the one that bought it', (string)$h->get('htr_external_order_item_id'));
check((int)$changed_site->paying_line()->key === (int)$new_plan->key && !$changed_site->order_closed(), 'the newer line is the one that pays for it, so its billing is not over');
$provider = new CustomerCloudFulfillment();
check($provider->tellsBuyerOfEnding($new_plan) && $provider->tellsBuyerOfEnding($old_plan), 'hosting tells its buyer of the ending of either line, not the store as well');
check(strpos($provider->cancelNotice($new_plan), (string)$changed_site->get('cvp_domain')) !== false, 'the cancel question on the newer line says what happens to the site',
	$provider->cancelNotice($new_plan));
check($provider->tellsBuyerOfEnding($line('active')) === false, 'a line no site is on is the store\'s to tell of');
$beside = $line('active');
$beside->set('odi_stripe_subscription_id', 'sub_hlr_' . $t . '_kept');
$beside->save();
$kept_line = $line('active');
$kept_line->set('odi_stripe_subscription_id', 'sub_hlr_' . $t . '_kept');
$kept_line->save();
list(, $kept_site) = $passed($kept_line);
$ids = function (OrderItem $l): array { return array_map(function ($site) { return (int)$site->key; }, CustomerCloudProvision::paid_by($l)); };
check($ids($kept_line) === array((int)$kept_site->key) && $ids($beside) === array() && $provider->tellsBuyerOfEnding($beside) === false,
	'nor is a line beside the site\'s own, on the same subscription', json_encode(array($ids($kept_line), $ids($beside))));
$tells = function (string $signal) use ($new_plan, $h): string {
	HostedTrialSignals::handle_signal($signal, array('order_item_id' => (int)$new_plan->key));
	$h->load();
	return (string)$h->get('htr_state');
};
check($tells('subscription.payment_failed') === HostedTrial::STATE_GRACE && $tells('subscription.payment_recovered') === HostedTrial::STATE_SUBSCRIBED,
	'a payment of the newer line that fails winds the site down, and one that comes through stops that', (string)$h->get('htr_state'));
HostedTrialSignals::handle_signal('subscription.cancelled', array('order_item_id' => (int)$old_plan->key));
$h->load();
check((string)$h->get('htr_state') === HostedTrial::STATE_SUBSCRIBED, 'news of the replaced line does nothing', (string)$h->get('htr_state'));
$new_plan->set('odi_subscription_status', 'canceled');
$new_plan->set('odi_subscription_cancelled_time', $ago(0));
$new_plan->save();
$pass->invoke($watch, $changed_site);
$h->load();
check((string)$h->get('htr_state') === HostedTrial::STATE_GRACE && $changed_site->order_closed(), 'the newer line ending starts the wind-down of the site bought on the old one',
	(string)$h->get('htr_state'));
list($h) = $passed($new_plan);
check((string)$h->get('htr_state') === HostedTrial::STATE_GRACE, 'and that of a site bought on it', (string)$h->get('htr_state'));
// Changed again, and shut down since: a payment on the newest line brings it back, on the order it has.
$newest = $line('active');
$newest->set('odi_stripe_subscription_id', 'sub_hlr_' . $t);
$newest->save();
check((int)$changed_site->paying_line()->key === (int)$newest->key && (int)(HostedLateReturn::paying_line($changed_site)->key ?? 0) === (int)$newest->key,
	'changed twice, the newest line is what a return is asked of');
// Two sites of one buyer on a plan of its own: the line a change moved the first to is not free for the second.
$plan_b = new Product(NULL);
foreach (array('pro_name' => 'HLR B ' . $t, 'pro_link' => 'hlr-b-' . $t, 'pro_sbt_subscription_tier_id' => $tier->key) as $k => $v) { $plan_b->set($k, $v); }
$plan_b->save();
$on_b = function ($status, $cancelled, string $sub) use ($line, $plan_b, $t) {
	$l = $line($status, $cancelled);
	$l->set('odi_pro_product_id', $plan_b->key);
	$l->set('odi_stripe_subscription_id', 'sub_hlr_b_' . $sub . $t);
	$l->save();
	return $l;
};
$ended = $on_b('canceled', true, 'two');
$first = $on_b('canceled', true, 'one');
$first_now = $on_b('active', false, 'one');
list($p_one, $h_one) = $site($first, array('htr_state' => HostedTrial::STATE_SUBSCRIBED), false);
list($p_two) = $site($ended, array('htr_state' => HostedTrial::STATE_SHUTDOWN), false);
check(HostedTrialSignals::follow_plan_change($h_one) && (int)$h_one->get('htr_external_order_item_id') === (int)$first_now->key && !HostedTrialSignals::follow_plan_change($h_one),
	'a row moves once for one change');
check(HostedLateReturn::paying_line($p_two) === null, 'and the line it moved to brings back no other site of the buyer\'s',
	(string)(HostedLateReturn::paying_line($p_two)->key ?? 'none'));
$product->set('pro_sbt_subscription_tier_id', null);
$product->save();

section('The backups of a shut-down site whose subscription pays are kept');
$l = $line('active');
list($p, $h) = $site($l, array('htr_state' => HostedTrial::STATE_SHUTDOWN, 'htr_shelf_ends_time' => $ago(1)), false);
$did = $prune->invoke($watch, $p, $h);
$h->load();
check($did === 0 && trim((string)$h->get('htr_shelf_ends_time')) !== '' && (string)$h->get('htr_state') === HostedTrial::STATE_SHUTDOWN,
	'not pruned on their day', (string)$h->get('htr_note'));
check(strpos(implode(' ', $problems->getValue($watch)), $p->get('cvp_domain') . ': shut down, but its subscription pays') !== false,
	'and a person is told on every run');
$l->set('odi_subscription_status', 'canceled');
$l->save();
$did = $prune->invoke($watch, $p, $h);
$h->load();
check($did === 1 && $h->get('htr_shelf_ends_time') === null, 'once it no longer pays, they go');

section('A second grace period stops the site again');
list($p, $h) = $site($line('past_due'), array());
$old = new ManagementJob(NULL);
foreach (array('mjb_mgn_managed_node_id' => (int)$host_node->key, 'mjb_job_type' => 'hold_container', 'mjb_commands' => '[]',
	'mjb_status' => 'completed', 'mjb_result' => json_encode(array('action' => 'stop', 'done' => true)),
	'mjb_parameters' => json_encode(array('provision_id' => (int)$p->key, 'grace_end' => '1'))) as $k => $v) { $old->set($k, $v); }
$old->save();
$db->prepare("UPDATE mjb_management_jobs SET mjb_create_time = ?, mjb_completed_time = ? WHERE mjb_management_job_id = ?")
	->execute(array($ago(200), $ago(200), (int)$old->key));
$did = $shut->invoke($watch, $p, $h);
$h->load();
$asked = $holds($p);
check($did === 0 && (string)$h->get('htr_state') === HostedTrial::STATE_GRACE && count($asked) === 2,
	'the stop of an earlier grace period does not count: its host is asked again', (string)$h->get('htr_state') . ', ' . count($asked) . ' stop(s)');
$new = new ManagementJob((int)end($asked), TRUE);
$new->set('mjb_status', 'completed');
$new->set('mjb_result', json_encode(array('action' => 'stop', 'done' => true)));
$new->save();
check($shut->invoke($watch, $p, $h) === 1 && (string)$h->get('htr_state') === HostedTrial::STATE_SHUTDOWN,
	'once that stop is done the site is recorded as shut down');

section('A server deleted by hand at the provider counts as shut down');
/** A cloud account as its driver shows it: what it calls itself, the servers it lists, how it answers a shutdown. */
class LateReturnCloud implements CloudComputeProvider, CloudMachineTransfer, CloudAccountIdentity {
	public $name = 'Harness Cloud (user ours)';
	public $ids = array();
	public $refuse_shutdown = 404;
	public $refuse_list = 0;
	public $asked = array();
	public function shutdownInstance(string $id): void {
		$this->asked[] = 'shutdown';
		if ($this->refuse_shutdown) { throw new CloudComputeException('Harness API failed (' . $this->refuse_shutdown . ')', $this->refuse_shutdown); }
	}
	public function listInstances(): array {
		$this->asked[] = 'list';
		if ($this->refuse_list) { throw new CloudComputeException('Harness API failed (' . $this->refuse_list . ')', $this->refuse_list); }
		return array_map(function ($id) { return array('id' => $id, 'label' => 'x' . $id); }, $this->ids);
	}
	public function accountName(): string { return $this->name; }
	public function getInstanceTransfer(string $id): array { throw new CloudComputeException('not used'); }
	public function bootInstance(string $id): void { throw new CloudComputeException('not used'); }
	public function getTransfer(): array { throw new CloudComputeException('not used'); }
	public function createInstance(array $opts): array { throw new CloudComputeException('not used'); }
	public function getInstance(string $id): array { throw new CloudComputeException('not used'); }
	public function rebuildInstance(string $id, array $opts): array { throw new CloudComputeException('not used'); }
	public function deleteInstance(string $id): void { throw new CloudComputeException('nothing here may delete a server'); }
	public function setReverseDns(string $id, string $ip, string $hostname): array { throw new CloudComputeException('not used'); }
}
/** The same account at a provider whose API names no account. */
class LateReturnNamelessCloud implements CloudComputeProvider, CloudMachineTransfer {
	public $ids = array();
	public function shutdownInstance(string $id): void { throw new CloudComputeException('Harness API failed (404)', 404); }
	public function listInstances(): array { return array_map(function ($id) { return array('id' => $id, 'label' => 'x' . $id); }, $this->ids); }
	public function getInstanceTransfer(string $id): array { throw new CloudComputeException('not used'); }
	public function bootInstance(string $id): void { throw new CloudComputeException('not used'); }
	public function getTransfer(): array { throw new CloudComputeException('not used'); }
	public function createInstance(array $opts): array { throw new CloudComputeException('not used'); }
	public function getInstance(string $id): array { throw new CloudComputeException('not used'); }
	public function rebuildInstance(string $id, array $opts): array { throw new CloudComputeException('not used'); }
	public function deleteInstance(string $id): void { throw new CloudComputeException('nothing here may delete a server'); }
	public function setReverseDns(string $id, string $ip, string $hostname): array { throw new CloudComputeException('not used'); }
}
$cloud = new LateReturnCloud();
OperatorCloudAccount::$driver_factory = function ($token, $provider) use (&$cloud) { return $cloud; };
harness_defer(function () { OperatorCloudAccount::$driver_factory = null; });
$account = new OperatorCloudAccount(NULL);
$account->store_credential('hlr-token-' . $t);
$account->set('oca_account_name', 'Harness Cloud (user ours)');
$account->save();
$account->load();
// One listener stands in for all of them, so no superadmin is told.
$bus = new ReflectionProperty('SignalBus', 'subscribers_cache');
$bus->setValue(null, array('hlr' => array('signals' => array('*'), 'class' => 'LateReturnHeard', 'method' => 'hear')));
harness_defer(function () use ($bus) { $bus->setValue(null, null); });
class LateReturnHeard {
	public static $heard = array();
	public static function hear($signal, array $payload): void { self::$heard[] = array($signal, $payload); }
}
/** A Managed site at the end of its grace, its server $id in the account; its backups go $shelf_days from today. */
$managed = function (string $id, int $shelf_days = 59) use ($site, $line, $account) {
	list($p, $h) = $site($line('canceled', true), array('htr_shelf_ends_time' => gmdate('Y-m-d H:i:s', time() + $shelf_days * 86400)), false);
	$p->set('cvp_instance_id', $id);
	$p->set('cvp_oca_operator_cloud_account_id', (int)$account->key);
	$p->save();
	return array($p, $h);
};
$watch = new HostedTrialWatch();
$state = function ($p, $h) use ($watch, $shut, $problems) {
	$problems->setValue($watch, array());
	LateReturnHeard::$heard = array();
	$did = $shut->invoke($watch, $p, $h);
	$h->load();
	return array($did, (string)$h->get('htr_state'), implode(' ', $problems->getValue($watch)));
};
$days_kept = function ($h) { return (int)round((strtotime($h->get('htr_shelf_ends_time') . ' UTC') - time()) / 86400); };
$normal = HostedTrialSignals::shelf_days() - HostedTrialSignals::grace_days();

list($p, $h) = $managed('880001');
foreach (array(
	'a token that reaches another account' => function ($c) { $c->name = 'Somebody Else (user other)'; $c->ids = array('990009'); },
	'an account that does not answer its list' => function ($c) { $c->refuse_list = 500; },
	'a refused token' => function ($c) { $c->refuse_list = 401; },
	'an account that still lists the server' => function ($c) { $c->ids = array('880001'); },
	'a provider that is down' => function ($c) { $c->refuse_shutdown = 503; },
) as $what => $as) {
	$cloud = new LateReturnCloud();
	$as($cloud);
	list($did, $is, $why) = $state($p, $h);
	check($did === 0 && $is === HostedTrial::STATE_GRACE && $why !== '' && !LateReturnHeard::$heard, $what . ': nothing is recorded, and the run says why', $is . ' / ' . $why);
}
$cloud = new LateReturnCloud();
$cloud->ids = array('880002');
list($did, $is, $why) = $state($p, $h);
check($did === 1 && $is === HostedTrial::STATE_SHUTDOWN && trim((string)$h->get('htr_shutdown_time')) !== '' && $why === '',
	'the account on record answers and does not list it: it is shut down', $is . ' / ' . $why);
check($cloud->asked === array('shutdown', 'list'), 'asked in that same pass, and nothing else is asked of the cloud', json_encode($cloud->asked));
check($days_kept($h) === max(59, $normal), 'its backups go on the day already named', $days_kept($h) . ' days');
check(count(LateReturnHeard::$heard) === 1 && LateReturnHeard::$heard[0][0] === 'hosted.instance_gone', 'the operator is told it is gone, not asked to delete it',
	json_encode(array_column(LateReturnHeard::$heard, 0)));
$n = new ManagedNode((int)$p->get('cvp_mgn_managed_node_id'), TRUE);
check(strpos((string)$n->get('mgn_notes'), 'already deleted at the provider') !== false && !$n->get('mgn_uptime_enabled'), 'its node says so and is quiet', (string)$n->get('mgn_notes'));

list($p, $h) = $managed('880003', -20);
list($did, $is) = $state($p, $h);
check($did === 1 && $days_kept($h) === $normal, 'noticed late, past the day its backups were to go: they are kept the days that normally follow a shutdown', $days_kept($h) . ' days');
check($prune->invoke($watch, $p, $h) === 0 && trim((string)$h->get('htr_shelf_ends_time')) !== '', 'so the next pass prunes nothing');
check(HostedTrialWatch::keep_shelf_wait('') === '', 'a row with no day to prune gets none');

list($p, $h) = $managed('880004');
$cloud = new LateReturnCloud();
$cloud->refuse_shutdown = 0;
list($did, $is) = $state($p, $h);
check($did === 1 && $is === HostedTrial::STATE_SHUTDOWN && $cloud->asked === array('shutdown') && LateReturnHeard::$heard[0][0] === 'hosted.deletion_required',
	'one that is there is powered off and its deletion asked of a person', json_encode(array($cloud->asked, array_column(LateReturnHeard::$heard, 0))));

$cloud = new LateReturnNamelessCloud();
list($p, $h) = $managed('880005');
$cloud->ids = array('770001');
list($did, $is, $why) = $state($p, $h);
check($did === 0 && $is === HostedTrial::STATE_GRACE && strpos($why, 'lists none of the servers on record') !== false,
	'a provider that names no account: a token that sees none of our other servers proves nothing', $why);
$cloud->ids = array('880001');
list($did, $is) = $state($p, $h);
check($did === 1 && $is === HostedTrial::STATE_SHUTDOWN, 'one that sees another server of ours does');

$db->rollBack();
harness_finish();
