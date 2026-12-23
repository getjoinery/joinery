<?php
/** @joinery-test
 * name: stripe_customer_holder
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/store/includes/StripeHelper.php, public_html/plugins/store/data/stripe_customers_class.php]
 */
/**
 * A Stripe customer belongs to one account.
 *
 * An account changes its email address and someone else signs up with the old
 * one. Stripe still holds the first account's customer under that address, and
 * it is not the newcomer's: they would see the first person's card and
 * payments, and pay on them. Nor does a typed address prove anything: a guest
 * checkout makes an account from one, and Stripe may hold a customer under it
 * from another site or from an account since deleted.
 *
 * And a customer's address follows its account's (signal account.updated).
 *
 * StripeHelper runs as written on a double of the client; nothing reaches Stripe.
 *
 * Run: php plugins/store/tests/stripe_customer_holder_test.php
 *
 * @version 1.0
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

/** How long the SDK waits for Stripe, and how often it tries again. */
function sch_limits(): array {
	$http = \Stripe\HttpClient\CurlClient::instance();
	return array($http->getTimeout(), $http->getConnectTimeout(), \Stripe\Stripe::getMaxNetworkRetries());
}

/** The customers Stripe holds, and what was asked. */
class SchCustomers {
	public $held = array(), $asked = array(), $broken = false, $limits = null;
	public function all($p) {
		$this->asked[] = 'all';
		return array('data' => array_values(array_filter($this->held, function ($c) use ($p) { return $c['email'] === $p['email']; })));
	}
	public function retrieve($id) {
		$this->asked[] = 'retrieve';
		return $this->held[$id] ?? array('id' => $id, 'deleted' => true);
	}
	public function update($id, $p) {
		$this->asked[] = 'update ' . $id . ' ' . json_encode($p);
		$this->limits = sch_limits();
		if ($this->broken) throw new \Stripe\Exception\ApiConnectionException('no route for someone@example.com');
	}
	public function create($p) {
		$this->asked[] = 'create';
		$id = 'cus_sch_' . bin2hex(random_bytes(6));
		return $this->held[$id] = array('id' => $id, 'email' => $p['email'] ?? null);
	}
}

class SchStripe extends StripeHelper {
	public $customers;
	public function __construct(SchCustomers $customers, bool $test_mode) {
		$this->customers = $customers;
		$this->test_mode = $test_mode;
		(new ReflectionProperty('StripeHelper', 'stripe'))->setValue($this, (object)array('customers' => $customers));
	}
	public function settle_account(): void {}
}

foreach (array('test' => true, 'live' => false) as $mode => $is_test) {
	section("In $mode mode");
	$stripe = new SchStripe(new SchCustomers(), $is_test);
	$first = make_user('SchFirst' . $mode);
	$address = (string)$first->get('usr_email');
	$firsts = $stripe->get_or_create_stripe_customer($first);
	check(strpos((string)$firsts, 'cus_sch_') === 0 && $stripe->read_customer_id($first) === $firsts, 'an account\'s first payment makes its customer');

	// The address moves on: the account has another, and a newcomer has it.
	$first->set('usr_email', 'moved-' . $address);
	$first->save();
	$second = make_user('SchSecond' . $mode);
	$second->set('usr_email', $address);
	$second->save();
	$second->set('usr_email_is_verified', TRUE);
	$second->save();
	$seconds = $stripe->get_or_create_stripe_customer($second);
	check($seconds !== $firsts, 'someone who signs up with its old address gets a customer of their own', "$firsts / $seconds");
	check($stripe->read_customer_id($first) === $firsts && $stripe->read_customer_id($second) === $seconds, 'and each keeps theirs');

	// Newest first, as Stripe lists them: the newcomer's look finds both.
	$third = make_user('SchThird' . $mode);
	$third->set('usr_email', 'free-' . $address);
	$third->save();
	$free = $stripe->customers->create(array('email' => 'free-' . $address))['id'];
	$typed = make_user('SchTyped' . $mode);
	$typed->set('usr_email', 'typed-' . $address);
	$typed->save();
	$someones = $stripe->customers->create(array('email' => 'typed-' . $address))['id'];
	$stripe->customers->asked = array();
	$own = $stripe->get_or_create_stripe_customer($typed);
	check($own !== $someones && $stripe->read_customer_id($typed) === $own && $stripe->customers->asked === array('create'),
		'an address nobody confirmed finds no customer: the account gets its own', implode(',', $stripe->customers->asked));
	$third->set('usr_email_is_verified', TRUE);
	$third->save();
	$stripe->customers->asked = array();
	check($stripe->get_or_create_stripe_customer($third) === $free && $stripe->customers->asked === array('all'),
		'a customer nobody here holds is taken by a confirmed address', implode(',', $stripe->customers->asked));

	$stripe->customers->create(array('email' => 'moved-' . $address));
	$stripe->customers->asked = array();
	$shown = $stripe->get_customer($first);
	check(($shown['id'] ?? '') === $firsts && $stripe->customers->asked === array('retrieve') && $stripe->read_customer_id($first) === $firsts,
		'an account with a customer is shown that one, whatever else is under its address', json_encode($shown));

	$payer = make_user('SchPayer' . $mode);
	$stripe->record_checkout_customer($payer, null);
	check(!$stripe->read_customer_id($payer), 'a hosted checkout that made no customer records none');
	$stripe->record_checkout_customer($payer, $firsts);
	check(!$stripe->read_customer_id($payer), 'nor one another account holds');
	$stripe->record_checkout_customer($payer, (object)array('id' => 'cus_paid_on_' . $mode));
	check($stripe->read_customer_id($payer) === 'cus_paid_on_' . $mode, 'the customer it was paid on is recorded');
	$stripe->record_checkout_customer($payer, 'cus_later_' . $mode);
	check($stripe->read_customer_id($payer) === 'cus_paid_on_' . $mode, 'and one on record stays');
	unset($stripe->customers->held[$firsts]);
	check($stripe->get_customer($first) === null, 'and none when Stripe has deleted it');
}

section('A changed address reaches the customer');
$stripe = new SchStripe(new SchCustomers(), StripeHelper::isTestMode());
$column = StripeHelper::isTestMode() ? 'stc_customer_id_test' : 'stc_customer_id';
$clients = 0;
StripeHelper::$account_updated_stand_in = function () use ($stripe, &$clients) { $clients++; return $stripe; };
harness_defer(function () { StripeHelper::$account_updated_stand_in = null; });
$address = function () { return harness_fixture_email('sch' . bin2hex(random_bytes(4))); };
$loaded = function ($user) { return new User((int)$user->key, TRUE); };

$never_paid = $loaded(make_user('SchNever'));
$never_paid->set('usr_email', $address());
$never_paid->save();
check($clients === 0, 'an account that never paid makes no Stripe client');

$payer = $loaded(make_user('SchMover'));
$stripe->write_customer_id($payer, 'cus_mover');
$payer->set('usr_last_name', 'Renamed');
$payer->save();
check($clients === 0 && $stripe->customers->asked === array(), 'nor does a changed name');
\Stripe\Stripe::setMaxNetworkRetries(2);
$usual = sch_limits();
$to = $address();
$payer->set('usr_email', $to);
$payer->save();
check($stripe->customers->asked === array('update cus_mover ' . json_encode(array('email' => $to))), 'a changed address is sent to the customer, once', implode(' ', $stripe->customers->asked));
check($stripe->customers->limits === array(10, 5, 0) && sch_limits() === $usual, 'with one short try, and the usual limits after',
	json_encode(array($stripe->customers->limits, sch_limits(), $usual)));

$stripe->customers->asked = array();
$stripe->customers->broken = true;
$log = tempnam(sys_get_temp_dir(), 'sch');
$was = ini_set('error_log', $log);
$again = $address();
$payer->set('usr_email', $again);
$payer->save();
ini_set('error_log', (string)$was);
$said = (string)file_get_contents($log);
unlink($log);
check((string)$loaded($payer)->get('usr_email') === $again && count($stripe->customers->asked) === 1, 'Stripe out of reach does not stop the change');
check(strpos($said, 'account ' . $payer->key) !== false && strpos($said, 'someone@example.com') === false, 'and the log names the account, not an address', $said);
$stripe->customers->broken = false;
check(sch_limits() === $usual, 'and the usual limits are back then too', json_encode(sch_limits()));

$sharer = $loaded(make_user('SchSharer'));
$stripe->write_customer_id($sharer, 'cus_mover');
$stripe->customers->asked = array();
foreach (array($payer, $sharer) as $one) {
	$one->set('usr_email', $address());
	$one->save();
}
check($stripe->customers->asked === array(), 'a customer two accounts have on record is left alone, whichever moves', implode(' ', $stripe->customers->asked));

$leaver = $loaded(make_user('SchLeaver'));
$stripe->write_customer_id($leaver, 'cus_leaver');
$leaver->set('usr_username', 'schleaver' . substr(md5(uniqid('', true)), 0, 8));
$leaver->set('usr_email', NULL);
$leaver->save();
check($stripe->customers->asked === array('update cus_leaver ' . json_encode(array('email' => ''))), 'a removed address is cleared at Stripe', implode(' ', $stripe->customers->asked));

harness_finish();
