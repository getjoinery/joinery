<?php
/** @joinery-test
 * name: site_validations
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 * covers: [includes/SiteValidations.php, includes/CoreValidations.php, plugins/store/includes/StoreValidations.php, plugins/server_manager/includes/ServerManagerValidations.php, plugins/store/includes/StripeHelper.php]
 */
/**
 * SiteValidations (specs/site_validations_report.md WP1, R1, R15): the gate
 * every row passes before it may leave the site, and the checking classes'
 * declared words.
 *
 * Rows are written here and fed to the gate; no provider is called.
 *
 * Run: php tests/run.php --only=tests/core/site_validations_test.php
 *
 * @version 1.0
 */
if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$declared = array(
	'x.key' => array('reasons' => array('key_refused', 'unreachable'), 'detail' => array()),
	'x.hook' => array('reasons' => array('missing_events'), 'detail' => array('a.created', 'a.closed')),
	'x.tasks' => array('reasons' => array('task_inactive'), 'detail_keys' => array('SomeTask' => 'A label never sent')),
);
$row = function ($over = array()) {
	return array_merge(array('id' => 'x.hook', 'status' => 'fail', 'reason' => 'missing_events',
		'detail' => array('a.created'), 'message' => 'acct_1JMuwJ is missing a.created at https://example.org/hook'), $over);
};
$err = function ($id) { return array('id' => $id, 'status' => 'fail', 'reason' => 'error', 'detail' => array()); };

section('A declared row leaves with its four words, and no message');
$out = SiteValidations::gate_row($row(), $declared);
check($out === array('id' => 'x.hook', 'status' => 'fail', 'reason' => 'missing_events', 'detail' => array('a.created')),
	'id, status, reason and declared detail are kept; the message is gone', json_encode($out));
$out = SiteValidations::gate_row($row(array('extra' => 'acct_1JMuwJ', 'account' => array('id' => 'acct_1JMuwJ'))), $declared);
check(array_keys($out) === array('id', 'status', 'reason', 'detail') && strpos(json_encode($out), 'acct_') === false,
	'a fifth key is never copied', json_encode($out));
check(SiteValidations::gate_row($row(array('status' => 'pass', 'reason' => 'ok', 'detail' => array())), $declared)['reason'] === 'ok',
	'ok is a reason every check may answer');
check(SiteValidations::gate_row(array('id' => 'x.tasks', 'status' => 'fail', 'reason' => 'task_inactive', 'detail' => array('SomeTask')), $declared)['detail'] === array('SomeTask'),
	'detail_keys: an array\'s keys are detail words');
check(SiteValidations::gate_row(array('id' => 'x.tasks', 'status' => 'fail', 'reason' => 'task_inactive', 'detail' => array('A label never sent')), $declared) === $err('x.tasks'),
	'detail_keys: its values are not');

section('Anything undeclared leaves as fail / error, with no detail');
check(SiteValidations::gate_row($row(array('id' => 'acct_1JMuwJ')), $declared) === $err('unknown_check'), 'an undeclared id becomes unknown_check');
check(SiteValidations::gate_row($row(array('id' => 'x.key')), $declared, 'x.hook') === $err('unknown_check'), 'an id other than the one asked for becomes unknown_check');
check(SiteValidations::gate_row('not a row', $declared) === $err('unknown_check'), 'something that is not a row becomes unknown_check');
foreach (array('passed', 'PASS', '', null, 1, array('pass')) as $bad) {
	check(SiteValidations::gate_row($row(array('status' => $bad)), $declared) === $err('x.hook'), 'a status outside the four words: ' . json_encode($bad));
}
foreach (array('acct_1JMuwJ', 'key_refused', 'Missing events', null, array('missing_events')) as $bad) {
	check(SiteValidations::gate_row($row(array('reason' => $bad)), $declared) === $err('x.hook'), 'a reason this check does not declare: ' . json_encode($bad));
}
$bad_details = array(
	'an account id'                  => array('acct_1JMuwJ'),
	'a domain'                       => array('example.org'),
	'an exception\'s text'           => array('Invalid API Key provided: sk_live_****abcd'),
	'a nested list'                  => array(array('a.created')),
	'a number'                       => array(7),
	'a list longer than declared'    => array('a.created', 'a.closed', 'a.created'),
	'not a list'                     => 'a.created',
	'a declared word beside another' => array('a.created', 'jane@example.org'),
);
foreach ($bad_details as $what => $detail) {
	$out = SiteValidations::gate_row($row(array('detail' => $detail)), $declared);
	check($out === $err('x.hook'), 'detail holding ' . $what . ' leaves as error', json_encode($out));
}

section('The answer line');
$line = SiteValidations::format_output(array(SiteValidations::gate_row($row(), $declared)));
check(strpos($line, SiteValidations::LINE_PREFIX) === 0 && substr($line, -1) === "\n" && substr_count($line, "\n") === 1, 'one line, marked VALIDATIONS=');
$json = json_decode(substr($line, strlen(SiteValidations::LINE_PREFIX)), true);
check(is_array($json) && $json['version'] === 1 && count($json['checks']) === 1, 'version and checks', $line);
$failed = json_decode(substr(SiteValidations::failed_run_output(), strlen(SiteValidations::LINE_PREFIX)), true);
check($failed['checks'] === array($err('run')), 'a run that did not finish is one row, run / fail / error');

section('The checking classes');
$classes = SiteValidations::classes();
check(in_array('CoreValidations', $classes, true), 'core\'s checks always run');
$ids = array();
foreach ($classes as $class) {
	foreach ($class::CHECKS as $id => $spec) {
		check(!isset($ids[$id]), 'one class declares ' . $id);
		$ids[$id] = $class;
		check(preg_match('/^[a-z0-9._:-]{1,64}$/', $id) === 1, $id . ': the id fits the shape the management node keeps');
		foreach (array_merge(SiteValidations::COMMON_REASONS, $spec['reasons']) as $reason) {
			check(is_string($reason) && preg_match('/^[a-z0-9._:-]{1,64}$/', $reason) === 1, $id . ': reason ' . $reason . ' fits the shape');
		}
		foreach (SiteValidations::detail_words($spec) as $word) {
			if (!preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $word)) {
				check(false, $id . ': detail word ' . $word . ' fits the shape');
			}
		}
	}
}

// Every reason a class answers with a written word is one it declares for
// that check (the reverse, every declared reason reachable, is read from the
// same calls: a declared reason no call writes is dead).
foreach ($classes as $class) {
	$file = (new ReflectionClass($class))->getFileName();
	$src = file_get_contents($file);
	preg_match_all("/(?:SiteValidations::row\\(\\s*\\\$id,|\\\$answer\\()\\s*[^,]+,\\s*'([a-z_]+)'/", $src, $m);
	$written = array_unique($m[1]);
	check(count($written) >= 3, $class . ': its written reasons were found', json_encode($written));
	$all_declared = array();
	foreach ($class::CHECKS as $spec) {
		$all_declared = array_merge($all_declared, $spec['reasons']);
	}
	$all_declared = array_merge($all_declared, SiteValidations::COMMON_REASONS);
	foreach ($written as $reason) {
		check(in_array($reason, $all_declared, true), $class . ' answers ' . $reason . ', and declares it');
	}
}

section('Stripe: each webhook endpoint problem has its word, and missing events are declared detail');
if (class_exists('StripeHelper')) {
	$url = 'https://example.org/ajax/stripe_webhook';
	$ep = array('url' => $url, 'status' => 'disabled', 'api_version' => '2025-04-30', 'enabled_events' => array('invoice.paid'));
	$r = StripeHelper::assess_webhook_endpoints(array($ep), $url, 'stripe_regular');
	check($r['codes'] === array('endpoint_disabled', 'missing_events', 'api_version_too_new'), 'a code per problem, in order', json_encode($r['codes']));
	check($r['missing_events'] && !array_diff($r['missing_events'], StripeHelper::WEBHOOK_EVENTS), 'the missing events are WEBHOOK_EVENTS names');
	$gated = SiteValidations::gate_row(array('id' => 'stripe.live.webhook', 'status' => 'fail', 'reason' => 'missing_events',
		'detail' => $r['missing_events']), StoreValidations::CHECKS);
	check($gated['detail'] === $r['missing_events'], 'the gate lets every missing event through', json_encode($gated));
	$none = StripeHelper::assess_webhook_endpoints(array(), $url, 'stripe_regular');
	check($none['codes'] === array('no_endpoint') && $none['missing_events'] === array(), 'no endpoint');
	foreach (array('no_endpoint', 'endpoint_disabled', 'missing_events', 'api_version_too_new', 'cannot_read_endpoints') as $code) {
		check(in_array($code, StoreValidations::CHECKS['stripe.live.webhook']['reasons'], true), $code . ' is a declared webhook reason');
	}
} else {
	check(true, 'the store plugin is not active here: its checks are not run');
}

section('A check that throws, or answers nothing, is fail / error');
class SiteValidationsTestThrows {
	const CHECKS = array('t.throws' => array('reasons' => array(), 'detail' => array()));
	public static function run_check(string $id): array { throw new RuntimeException('Invalid API Key provided: sk_live_xyz'); }
}
$m = new ReflectionMethod('SiteValidations', 'run_one');
$m->setAccessible(true);
$thrown = $m->invoke(null, 'SiteValidationsTestThrows', 't.throws');
$gated = SiteValidations::gate_row($thrown, SiteValidationsTestThrows::CHECKS, 't.throws');
check($gated === $err('t.throws'), 'a throw leaves as error, its text kept off the row', json_encode($gated));
check(strpos($thrown['message'], 'Invalid API Key') !== false, 'the settings page still says why');

harness_finish();
