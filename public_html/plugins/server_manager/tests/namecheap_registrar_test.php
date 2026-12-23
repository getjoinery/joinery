<?php
/** @joinery-test
 * name: namecheap_registrar
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */
/**
 * The Namecheap registrar driver, against a mocked transport. No live calls in
 * any tier — a passing test must never buy a domain.
 *
 * Three things here are worth more than the rest:
 *
 *  - **The buyer is the registrant.** Namecheap wants four contact sets and
 *    fills them from the account if you let it. A create call that quietly
 *    named the operator would produce a working domain the buyer does not
 *    legally own, which is the one promise this whole feature makes. So the
 *    test reads the outgoing parameters and asserts all four are the buyer's.
 *  - **Transient versus terminal.** A 500 retried next tick costs nothing; a
 *    refusal retried forever spams a registrar with a request it will always
 *    decline, and a transient failure treated as terminal parks a paid order
 *    for a human over a five-second blip. Both directions are asserted.
 *  - **"Not in this account" is a value, not an error.** It is the signal that
 *    a hand-over completed. Thrown instead of returned, graduation would never
 *    be noticed and the buyer would keep being told to finish a step they had
 *    already finished.
 *
 * Sections: availability parsing; pricing; registration parameters; expiry and
 * custody; error classification; the sandbox switch; phone normalization.
 *
 * Run: php plugins/server_manager/tests/namecheap_registrar_test.php
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('plugins/server_manager/includes/domain_registrar/NamecheapRegistrar.php'));

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;

// Credentials the driver needs to think it is configured. In memory only.
harness_set_setting_mem('server_manager_namecheap_api_user', 'testoperator');
harness_set_setting_mem('server_manager_namecheap_api_key', 'not-a-real-key');
harness_set_setting_mem('server_manager_namecheap_client_ip', '203.0.113.10');
// '0', not '': Globalvars falls through to the database for an in-memory
// blank, and a deployment with the sandbox ON would then run these checks
// against the sandbox URL. The driver reads '0' as off.
harness_set_setting_mem('server_manager_namecheap_sandbox', '0');

/** A registrar wired to a scripted queue of responses, plus the request log. */
function ncp_driver(array $responses): array {
	$mock = new MockHandler($responses);
	$stack = HandlerStack::create($mock);
	// ArrayObject, not a plain array: the history middleware appends through
	// the reference it captured, and returning a copied array would hand back
	// the empty snapshot taken here.
	$log = new ArrayObject();
	$stack->push(Middleware::history($log));
	return array(new NamecheapRegistrar(new Client(array('handler' => $stack))), $log);
}

/** The query/form parameters of a logged request. */
function ncp_params($transaction): array {
	$request = $transaction['request'];
	$query = array();
	parse_str((string)$request->getUri()->getQuery(), $query);
	$body = (string)$request->getBody();
	if ($body !== '') {
		$form = array();
		parse_str($body, $form);
		$query = array_merge($query, $form);
	}
	return $query;
}

// The namespace is the live API's own. A fixture without it let a reader that
// only works on namespace-less XML pass here and fail on every real answer.
function ncp_xml(string $inner, string $status = 'OK'): Response {
	return new Response(200, array('Content-Type' => 'text/xml'),
		'<?xml version="1.0" encoding="utf-8"?>'
		. '<ApiResponse Status="' . $status . '" xmlns="http://api.namecheap.com/xml.response">' . $inner . '</ApiResponse>');
}

function ncp_pricing_xml(string $tld, string $your_price): string {
	return '<CommandResponse Type="namecheap.users.getPricing"><UserGetPricingResult>'
		. '<ProductType Name="domains"><ProductCategory Name="register">'
		. '<Product Name="' . $tld . '">'
		. '<Price Duration="1" DurationType="YEAR" Price="13.98" RegularPrice="13.98" '
		. 'YourPrice="' . $your_price . '" Currency="USD"/>'
		. '</Product></ProductCategory></ProductType></UserGetPricingResult></CommandResponse>';
}

// ---------------------------------------------------------------------------
section('Availability, read from the registry answer');

list($driver, $log) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.check">'
		. '<DomainCheckResult Domain="free-name.com" Available="true" ErrorNo="0" '
		. 'IsPremiumName="false" IcannFee="0.18"/>'
		. '<DomainCheckResult Domain="taken-name.com" Available="false" ErrorNo="0" '
		. 'IsPremiumName="false" IcannFee="0.18"/>'
		. '</CommandResponse>'),
	ncp_xml(ncp_pricing_xml('com', '10.28')),
	ncp_xml(ncp_pricing_xml('com', '10.28')),   // the renewal price (RENEW)
));
$answers = $driver->checkAvailability(array('free-name.com', 'taken-name.com'));

check(!empty($answers['free-name.com']['available']), 'a free name reads as available');
check(empty($answers['taken-name.com']['available']), 'a taken name reads as unavailable');
check($answers['free-name.com']['price_year'] === '10.46',
	'the price is the wholesale price plus the ICANN fee',
	'got: ' . var_export($answers['free-name.com']['price_year'], true));
check($answers['taken-name.com']['price_year'] === null, 'a taken name is not priced');
check(trim((string)$answers['taken-name.com']['message']) !== '',
	'a taken name says so in words the buyer can read');
check($answers['free-name.com']['renew_year'] === '14.16',
	'the renewal is the registrar\'s list price plus the ICANN fee: what the buyer pays in their own account',
	'got: ' . var_export($answers['free-name.com']['renew_year'] ?? null, true));
check($answers['taken-name.com']['renew_year'] === null, 'a taken name has no renewal price');
check(count($log) === 3 && ncp_params($log[1])['ActionName'] === 'REGISTER' && ncp_params($log[2])['ActionName'] === 'RENEW',
	'one check call, then the registration and the renewal price', 'calls: ' . count($log));
check(ncp_params($log[0])['DomainList'] === 'free-name.com,taken-name.com',
	'both names go in one check call');

section('A name the API said nothing about is never assumed free');

list($driver) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.check"></CommandResponse>'),
));
$answers = $driver->checkAvailability(array('silent-name.com'));
check(isset($answers['silent-name.com']), 'the name still gets an answer row');
check(empty($answers['silent-name.com']['available']),
	'silence is unavailable — never "sure, sell it"');

section('A renewal price that cannot be read leaves the quote standing');

list($driver) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.check">'
		. '<DomainCheckResult Domain="quiet.com" Available="true" ErrorNo="0" IsPremiumName="false" IcannFee="0"/>'
		. '</CommandResponse>'),
	ncp_xml(ncp_pricing_xml('com', '9.00')),
));
$answers = $driver->checkAvailability(array('quiet.com'));
check(!empty($answers['quiet.com']['available']) && $answers['quiet.com']['price_year'] === '9.00'
	&& $answers['quiet.com']['renew_year'] === null, 'available and priced, with no renewal price shown');

section('A premium name is declined, and says why');

list($driver) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.check">'
		. '<DomainCheckResult Domain="jewel.com" Available="true" ErrorNo="0" '
		. 'IsPremiumName="true" PremiumRegistrationPrice="4500.00" IcannFee="0.18"/>'
		. '</CommandResponse>'),
));
$answers = $driver->checkAvailability(array('jewel.com'));
check(empty($answers['jewel.com']['available']), 'a premium name is not sold');
check(!empty($answers['jewel.com']['premium']), 'it is reported as premium, not merely taken');
check(stripos((string)$answers['jewel.com']['message'], 'premium') !== false,
	'the message names the real reason');

section('The per-TLD price is looked up once, then reused');

list($driver, $log) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.check">'
		. '<DomainCheckResult Domain="one.com" Available="true" ErrorNo="0" IsPremiumName="false" IcannFee="0"/>'
		. '<DomainCheckResult Domain="two.com" Available="true" ErrorNo="0" IsPremiumName="false" IcannFee="0"/>'
		. '</CommandResponse>'),
	ncp_xml(ncp_pricing_xml('com', '9.00')),
	ncp_xml(ncp_pricing_xml('com', '9.00')),
));
$answers = $driver->checkAvailability(array('one.com', 'two.com'));
check($answers['one.com']['price_year'] === '9.00' && $answers['two.com']['price_year'] === '9.00',
	'both .com names get the same price');
check(count($log) === 3, 'each price is looked up once for the TLD, not once per name',
	'calls: ' . count($log));

// ---------------------------------------------------------------------------
section('Registration names the BUYER as owner, in all four contact sets');

$buyer = array(
	'first_name' => 'Jane', 'last_name' => 'Smith',
	'address1' => '14 Elm Street', 'city' => 'Springfield',
	'state_province' => 'IL', 'postal_code' => '62704',
	'country' => 'us', 'phone' => '+1 555 123 4567',
	'email' => 'jane@example.com',
);

list($driver, $log) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.create">'
		. '<DomainCreateResult Domain="smithfamily.com" Registered="true" ChargedAmount="10.46" '
		. 'DomainID="1234" OrderID="99" TransactionID="88" WhoisguardEnable="true" '
		. 'NonRealTimeDomain="false"/></CommandResponse>'),
	ncp_xml('<CommandResponse Type="namecheap.domains.getInfo">'
		. '<DomainGetInfoResult Status="Ok" DomainName="smithfamily.com">'
		. '<DomainDetails><CreatedDate>08/25/2026</CreatedDate>'
		. '<ExpiredDate>08/25/2027</ExpiredDate></DomainDetails>'
		. '<Whoisguard Enabled="True"><ID>777</ID></Whoisguard>'
		. '</DomainGetInfoResult></CommandResponse>'),
));
$result = $driver->register('smithfamily.com', $buyer, 1);
$sent = ncp_params($log[0]);

check((string)$sent['Years'] === '1', 'exactly one year is bought — no upfront padding');
check(strtolower((string)$sent['AddFreeWhoisguard']) === 'yes', 'free WHOIS privacy is requested');
check(strtolower((string)$sent['WGEnabled']) === 'yes', 'and switched on in the same call');
foreach (array('Registrant', 'Tech', 'Admin', 'AuxBilling') as $role) {
	check(($sent[$role . 'FirstName'] ?? '') === 'Jane' && ($sent[$role . 'LastName'] ?? '') === 'Smith',
		$role . ' is the buyer, not the operator');
	check(($sent[$role . 'EmailAddress'] ?? '') === 'jane@example.com',
		$role . ' email is the buyer\'s');
	check(($sent[$role . 'Phone'] ?? '') === '+1.5551234567',
		$role . ' phone is normalized to +CC.NNNN', 'got: ' . ($sent[$role . 'Phone'] ?? ''));
	check(($sent[$role . 'Country'] ?? '') === 'US', $role . ' country is upper-case ISO-2');
}
check($result['expiry'] === '2027-08-25 00:00:00',
	'the expiry is read from the registrar, not computed from today',
	'got: ' . var_export($result['expiry'], true));

section('A registration the registrar did not confirm is a failure');

list($driver) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.create">'
		. '<DomainCreateResult Domain="smithfamily.com" Registered="false"/></CommandResponse>'),
));
$threw = null;
try { $driver->register('smithfamily.com', $buyer, 1); }
catch (DomainRegistrarException $e) { $threw = $e; }
check($threw !== null, 'Registered="false" throws rather than reporting success');
check($threw && $threw->transient === false, 'and it is terminal, not retried forever');

// ---------------------------------------------------------------------------
section('Expiry and custody');

list($driver) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.getInfo">'
		. '<DomainGetInfoResult Status="Ok" DomainName="smithfamily.com">'
		. '<DomainDetails><ExpiredDate>03/04/2028</ExpiredDate></DomainDetails>'
		. '</DomainGetInfoResult></CommandResponse>'),
));
$read_expiry = $driver->getExpiry('smithfamily.com');
check($read_expiry === '2028-03-04 00:00:00',
	'the m/d/Y expiry is stored as UTC', 'got: ' . var_export($read_expiry, true));

list($driver) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.getInfo">'
		. '<DomainGetInfoResult Status="Ok" DomainName="ours.com">'
		. '<DomainDetails><ExpiredDate>03/04/2028</ExpiredDate></DomainDetails>'
		. '</DomainGetInfoResult></CommandResponse>'),
));
check($driver->inAccount('ours.com') === true, 'a domain we hold reports in-account');

section('Whether we hold a name is read from our own list, not from a refusal\'s words');

$refused = function (string $text) { return ncp_xml('<Errors><Error Number="1">' . $text . '</Error></Errors>', 'ERROR'); };
$listed = function (string ...$names) {
	$rows = '';
	foreach ($names as $name) { $rows .= '<Domain Name="' . $name . '" Expires="03/04/2028"/>'; }
	return ncp_xml('<CommandResponse Type="namecheap.domains.getList"><DomainGetListResult>' . $rows . '</DomainGetListResult></CommandResponse>');
};
/** What $ask answers: its value, or the exception's words; and the commands sent. */
$answer = function (string $ask, string $domain, array $responses): array {
	list($driver, $log) = ncp_driver($responses);
	try { $said = $driver->$ask($domain); }
	catch (DomainRegistrarException $e) { $said = 'threw: ' . $e->getMessage(); }
	$sent = array();
	foreach ($log as $one) { $sent[] = str_replace('namecheap.domains.', '', (string)(ncp_params($one)['Command'] ?? '')); }
	return array($said, $sent);
};
foreach (array('Domain is invalid', 'Domain not found', 'Access denied') as $words) {
	$got = $answer('inAccount', 'gone.com', array($refused($words), $listed()));
	check($got === array(false, array('getInfo', 'getList')), 'refused with "' . $words . '" and not on our list: it has left us, a value and never an exception',
		json_encode($got));
}
$got = $answer('getExpiry', 'gone.com', array($refused('Domain is invalid'), $listed()));
check($got[0] === null, 'and has no expiry to read', json_encode($got));
$got = $answer('inAccount', 'gone.com', array($refused('Domain is invalid'), $listed('not-gone.com')));
check($got[0] === false, 'a longer name we hold is not mistaken for it', json_encode($got));
$got = $answer('inAccount', 'ours.com', array($refused('Access denied'), $listed('Ours.com')));
check(is_string($got[0]) && strpos($got[0], 'Access denied') !== false, 'on our list, getInfo\'s own refusal is what the operator reads', json_encode($got));
$got = $answer('inAccount', 'ours.com', array($refused('API Key is invalid'), $refused('API Key is invalid')));
check(is_string($got[0]) && strpos($got[0], 'API Key is invalid') !== false, 'a bad credential is not mistaken for a completed hand-over', json_encode($got));
$got = $answer('inAccount', 'ours.com', array($refused('Domain is invalid'), ncp_xml('<CommandResponse/>')));
check(is_string($got[0]), 'nor is an answer with no list in it', json_encode($got));
$got = $answer('inAccount', 'ours.com', array(ncp_xml('<CommandResponse/>'), $listed('ours.com')));
check(is_string($got[0]) && $got[1] === array('getInfo', 'getList'), 'nor is an answer with no domain in it, while the name is on our list', json_encode($got));
$got = $answer('inAccount', 'ours.com', array($refused('Too many requests')));
check(is_string($got[0]) && $got[1] === array('getInfo'), 'a passing refusal asks nothing more, and is tried again next tick', json_encode($got));

// ---------------------------------------------------------------------------
section('Transient and terminal are told apart');

$request = new Request('GET', 'https://api.namecheap.com/xml.response');
list($driver) = ncp_driver(array(
	new RequestException('server error', $request, new Response(500)),
));
$threw = null;
try { $driver->getExpiry('a.com'); } catch (DomainRegistrarException $e) { $threw = $e; }
check($threw && $threw->transient === true, 'a 500 is transient — retried next tick');

list($driver) = ncp_driver(array(
	new RequestException('rate limited', $request, new Response(429)),
));
$threw = null;
try { $driver->getExpiry('a.com'); } catch (DomainRegistrarException $e) { $threw = $e; }
check($threw && $threw->transient === true, 'a 429 is transient');

list($driver) = ncp_driver(array(
	new RequestException('connection refused', $request),
));
$threw = null;
try { $driver->getExpiry('a.com'); } catch (DomainRegistrarException $e) { $threw = $e; }
check($threw && $threw->transient === true, 'a network failure is transient');

list($driver) = ncp_driver(array(
	new RequestException('bad request', $request, new Response(400)),
	new RequestException('bad request', $request, new Response(400)),
));
$threw = null;
try { $driver->getExpiry('a.com'); } catch (DomainRegistrarException $e) { $threw = $e; }
check($threw && $threw->transient === false, 'a 400 is terminal — repeating it changes nothing');

list($driver) = ncp_driver(array(
	ncp_xml('<Errors><Error Number="1">Too many requests</Error></Errors>', 'ERROR'),
));
$threw = null;
try { $driver->getExpiry('a.com'); } catch (DomainRegistrarException $e) { $threw = $e; }
check($threw && $threw->transient === true, 'a rate-limit-shaped API error is transient too');

list($driver) = ncp_driver(array(
	ncp_xml('<Errors><Error Number="1011150">Parameter ClientIp is not a valid IP</Error></Errors>', 'ERROR'),
	ncp_xml('<Errors><Error Number="1011150">Parameter ClientIp is not a valid IP</Error></Errors>', 'ERROR'),
));
$threw = null;
try { $driver->getExpiry('a.com'); } catch (DomainRegistrarException $e) { $threw = $e; }
check($threw && $threw->transient === false, 'an ordinary API refusal is terminal');

list($driver) = ncp_driver(array(
	ncp_xml('<Errors><Error Number="1011147">IP not in whitelist</Error></Errors>', 'ERROR'),
	ncp_xml('<Errors><Error Number="1011147">IP not in whitelist</Error></Errors>', 'ERROR'),
));
$threw = null;
try { $driver->getExpiry('a.com'); } catch (DomainRegistrarException $e) { $threw = $e; }
check($threw && strpos($threw->getMessage(), '203.0.113.10') !== false,
	'the allowlist error names the address the operator has to add',
	'got: ' . ($threw ? $threw->getMessage() : ''));

// ---------------------------------------------------------------------------
section('The sandbox setting really changes where calls go');

list($driver, $log) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.getInfo">'
		. '<DomainGetInfoResult Status="Ok"><DomainDetails><ExpiredDate>01/01/2028</ExpiredDate>'
		. '</DomainDetails></DomainGetInfoResult></CommandResponse>'),
));
$driver->getExpiry('a.com');
check(strpos((string)$log[0]['request']->getUri(), 'api.namecheap.com') !== false,
	'production calls go to the live endpoint');

harness_set_setting_mem('server_manager_namecheap_sandbox', '1');
list($driver, $log) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.getInfo">'
		. '<DomainGetInfoResult Status="Ok"><DomainDetails><ExpiredDate>01/01/2028</ExpiredDate>'
		. '</DomainDetails></DomainGetInfoResult></CommandResponse>'),
));
$driver->getExpiry('a.com');
check(strpos((string)$log[0]['request']->getUri(), 'api.sandbox.namecheap.com') !== false,
	'with the sandbox on, nothing reaches the real registrar',
	'went to: ' . (string)$log[0]['request']->getUri());
harness_set_setting_mem('server_manager_namecheap_sandbox', '0');

// ---------------------------------------------------------------------------
section('A phone number is never guessed at');

$good = array(
	'+1 555 123 4567'   => '+1.5551234567',
	'+1.5551234567'     => '+1.5551234567',
	'(+1) 555-123-4567' => '+1.5551234567',
	'+442079460000'     => '+44.2079460000',
	'+44 20 7946 0000'  => '+44.2079460000',
	'001 555 123 4567'  => '+1.5551234567',
);
foreach ($good as $raw => $expected) {
	check(NamecheapRegistrar::normalizePhone($raw) === $expected,
		'"' . $raw . '" becomes ' . $expected,
		'got: ' . NamecheapRegistrar::normalizePhone($raw));
}

// This is the important one. "5551234567" is a US number to whoever typed it
// and a Brazilian one to a prefix table; inferring would stamp a stranger's
// country code onto a public WHOIS record. Refusing costs one correction.
foreach (array('5551234567', '555 123 4567', '', 'abc', '+1 555', '+') as $bad) {
	check(NamecheapRegistrar::normalizePhone($bad) === '',
		var_export($bad, true) . ' is refused rather than guessed',
		'got: ' . NamecheapRegistrar::normalizePhone($bad));
}

check((new NamecheapRegistrar())->normalizeRegistrantPhone('+1 555 123 4567') === '+1.5551234567',
	'the seam method and the static agree');

section('DNS stays with the DNS stack');

$driver = new NamecheapRegistrar();
check($driver->dnsDriverKey() === 'namecheap',
	'the registrar names a DnsDriverRegistry key rather than publishing records itself');
$credential = $driver->dnsCredential();
check(isset($credential['api_user'], $credential['api_key'], $credential['client_ip']),
	'and hands over exactly the fields NamecheapDnsDriver::credentialFields() declares');
// Plus the endpoint: a sandbox key is invalid at the live API, so the driver
// has to be sent where the name was registered.
harness_set_setting_mem('server_manager_namecheap_sandbox', '1');
check(($driver->dnsCredential()['api_base'] ?? '') === NamecheapRegistrar::API_BASE_SANDBOX,
	'with the sandbox on, the DNS driver is pointed at the sandbox endpoint');
harness_set_setting_mem('server_manager_namecheap_sandbox', '0');
check(($driver->dnsCredential()['api_base'] ?? '') === NamecheapRegistrar::API_BASE,
	'with it off, at the live endpoint');
check($driver->graduationMechanism() === 'account_push',
	'custody moves by account push, so the pipeline queues an operator task');

// ---------------------------------------------------------------------------
section('A promotion code rides the quote AND the registration, or neither');

/** A pricing answer carrying the coupon price the registrar computed. */
function ncp_coupon_pricing_xml(string $tld, string $your_price, string $coupon_price): string {
	return '<CommandResponse Type="namecheap.users.getPricing"><UserGetPricingResult>'
		. '<ProductType Name="domains"><ProductCategory Name="register">'
		. '<Product Name="' . $tld . '">'
		. '<Price Duration="1" DurationType="YEAR" Price="13.98" RegularPrice="13.98" '
		. 'YourPrice="' . $your_price . '" CouponPrice="' . $coupon_price . '" Currency="USD"/>'
		. '</Product></ProductCategory></ProductType></UserGetPricingResult></CommandResponse>';
}

// No code set: nothing is sent, and a CouponPrice the registrar happens to
// return is ignored — the operator did not ask for it and would not be
// charged it.
harness_set_setting_mem('server_manager_namecheap_promotion_code', '');
if (NamecheapRegistrar::promotionCode() !== '') {
	// An in-memory blank falls through to the database, so on a deployment
	// that holds a real code the no-code case cannot be staged.
	harness_skip('no-code case', 'this deployment has a promotion code set; the no-code checks cannot be staged in memory');
} else {
	list($driver, $log) = ncp_driver(array(
		ncp_xml('<CommandResponse Type="namecheap.domains.check">'
			. '<DomainCheckResult Domain="coupon-none.com" Available="true" ErrorNo="0" IsPremiumName="false" IcannFee="0"/>'
			. '</CommandResponse>'),
		ncp_xml(ncp_coupon_pricing_xml('com', '10.00', '8.00')),
	));
	$answers = $driver->checkAvailability(array('coupon-none.com'));
	check(!isset(ncp_params($log[1])['PromotionCode']), 'with no code set, the pricing call carries no PromotionCode');
	check($answers['coupon-none.com']['price_year'] === '10.00',
		'and the quote is YourPrice even when the answer carries a CouponPrice',
		'got: ' . var_export($answers['coupon-none.com']['price_year'], true));
}

// A code set: it is sent, and the quote is what the coupon brings the price to.
harness_set_setting_mem('server_manager_namecheap_promotion_code', 'TESTCODE20');
list($driver, $log) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.check">'
		. '<DomainCheckResult Domain="coupon-yes.com" Available="true" ErrorNo="0" IsPremiumName="false" IcannFee="0.18"/>'
		. '</CommandResponse>'),
	ncp_xml(ncp_coupon_pricing_xml('com', '10.00', '8.00')),
));
$answers = $driver->checkAvailability(array('coupon-yes.com'));
check((ncp_params($log[1])['PromotionCode'] ?? '') === 'TESTCODE20', 'the pricing call passes the code as PromotionCode');
check($answers['coupon-yes.com']['price_year'] === '8.18',
	'the quote is CouponPrice plus the ICANN fee', 'got: ' . var_export($answers['coupon-yes.com']['price_year'], true));

// A TLD the code does not cover answers with an empty CouponPrice: the quote
// falls back to YourPrice, which is also what the registration will charge.
list($driver, $log) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.check">'
		. '<DomainCheckResult Domain="coupon-excluded.org" Available="true" ErrorNo="0" IsPremiumName="false" IcannFee="0"/>'
		. '</CommandResponse>'),
	ncp_xml(ncp_coupon_pricing_xml('org', '11.00', '')),
));
$answers = $driver->checkAvailability(array('coupon-excluded.org'));
check($answers['coupon-excluded.org']['price_year'] === '11.00',
	'an excluded ending quotes at YourPrice', 'got: ' . var_export($answers['coupon-excluded.org']['price_year'], true));

// The registration carries the same code, so the two sides of the paid-line
// guard see the same price.
list($driver, $log) = ncp_driver(array(
	ncp_xml('<CommandResponse Type="namecheap.domains.create">'
		. '<DomainCreateResult Domain="coupon-yes.com" Registered="true" ChargedAmount="8.18" '
		. 'DomainID="1235" OrderID="100" TransactionID="89" WhoisguardEnable="true" '
		. 'NonRealTimeDomain="false"/></CommandResponse>'),
	ncp_xml('<CommandResponse Type="namecheap.domains.getInfo">'
		. '<DomainGetInfoResult Status="Ok" DomainName="coupon-yes.com">'
		. '<DomainDetails><CreatedDate>08/25/2026</CreatedDate>'
		. '<ExpiredDate>08/25/2027</ExpiredDate></DomainDetails>'
		. '<Whoisguard Enabled="True"><ID>778</ID></Whoisguard>'
		. '</DomainGetInfoResult></CommandResponse>'),
));
$driver->register('coupon-yes.com', $buyer, 1);
check((ncp_params($log[0])['PromotionCode'] ?? '') === 'TESTCODE20', 'the create call passes the same PromotionCode');
harness_set_setting_mem('server_manager_namecheap_promotion_code', '');

harness_finish();
