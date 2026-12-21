<?php
/**
 * StoreValidations — the payment checks Payment Settings runs: each Stripe
 * key and its webhook endpoint, live and test, the webhook signing secrets,
 * and each PayPal credential. See SiteValidations for the row and the gate;
 * CHECKS is literal strings and StripeHelper::WEBHOOK_EVENTS only
 * (site_validations_gate).
 *
 * The provider calls, all reads: Stripe's account (GET) and webhook
 * endpoints (GET) with each key, and a PayPal access token request, whose
 * token is thrown away at once (PaypalHelper::credentials_check). Live checks
 * run on the live side and test checks on the test side (TestMode), whatever
 * the session says; a site that is all test mode (the debug setting) answers
 * skip for its live checks.
 *
 * Not configured is skip, never fail; a network fault is unreachable, never
 * key_refused.
 *
 * @version 1.1 - any Stripe refusal is the run's one answer for that mode (R21); PayPal unreachable is a
 *   warning while PayPal checkout is off, as a refused key is (R23)
 * @version 1.0 (specs/site_validations_report.md WP1)
 */
class StoreValidations {

	const CHECKS = array(
		'stripe.live.key' => array(
			'reasons' => array('not_configured', 'test_mode_site', 'half_configured', 'org_key', 'wrong_key_kind',
				'key_refused', 'cannot_read_account', 'unreachable'),
			'detail'  => array(),
		),
		'stripe.live.webhook' => array(
			'reasons' => array('not_configured', 'test_mode_site', 'key_not_working', 'no_endpoint', 'endpoint_disabled',
				'missing_events', 'api_version_too_new', 'cannot_read_endpoints', 'key_refused', 'unreachable'),
			'detail'  => StripeHelper::WEBHOOK_EVENTS,
		),
		'stripe.test.key' => array(
			'reasons' => array('not_configured', 'half_configured', 'org_key', 'wrong_key_kind',
				'key_refused', 'cannot_read_account', 'unreachable'),
			'detail'  => array(),
		),
		'stripe.test.webhook' => array(
			'reasons' => array('not_configured', 'key_not_working', 'no_endpoint', 'endpoint_disabled',
				'missing_events', 'api_version_too_new', 'cannot_read_endpoints', 'key_refused', 'unreachable'),
			'detail'  => StripeHelper::WEBHOOK_EVENTS,
		),
		'stripe.webhook_secrets' => array(
			'reasons' => array('not_configured', 'live_missing', 'test_missing', 'none_saved', 'malformed'),
			'detail'  => array('live', 'test'),
		),
		'stripe.same_account' => array(
			'reasons' => array('not_checked', 'different_accounts'),
			'detail'  => array(),
		),
		'paypal.live.key' => array(
			'reasons' => array('not_configured', 'test_mode_site', 'half_configured', 'key_refused', 'unreachable', 'failed'),
			'detail'  => array(),
		),
		'paypal.test.key' => array(
			'reasons' => array('not_configured', 'half_configured', 'key_refused', 'unreachable', 'failed'),
			'detail'  => array(),
		),
	);

	/** Each mode's Stripe answer, asked once a run: mode => ['row' => key row, 'helper' => ?StripeHelper, 'account_id' => ?string]. */
	private static $stripe = array();

	/** Forget the last run's answers (SiteValidations calls it before each run). */
	public static function begin_run(): void {
		self::$stripe = array();
	}

	public static function run_check(string $id): array {
		switch ($id) {
			case 'stripe.live.key':        return self::stripe('live')['row'];
			case 'stripe.test.key':        return self::stripe('test')['row'];
			case 'stripe.live.webhook':    return self::stripe_webhook('live');
			case 'stripe.test.webhook':    return self::stripe_webhook('test');
			case 'stripe.webhook_secrets': return self::webhook_secrets();
			case 'stripe.same_account':    return self::same_account();
			case 'paypal.live.key':        return self::paypal('live');
			case 'paypal.test.key':        return self::paypal('test');
		}
		throw new Exception('StoreValidations has no check ' . $id);
	}

	/** Run $fn on the side a mode names. */
	private static function on_side(string $mode, callable $fn) {
		return $mode === 'test' ? TestMode::on_test_side($fn) : TestMode::on_live_side($fn);
	}

	private static function setting(string $name): string {
		return trim((string)Globalvars::get_instance()->get_setting($name));
	}

	/** One mode's key, asked of Stripe once a run. */
	private static function stripe(string $mode): array {
		if (isset(self::$stripe[$mode])) {
			return self::$stripe[$mode];
		}
		$id = 'stripe.' . $mode . '.key';
		$label = $mode === 'live' ? 'Live' : 'Test';
		$answer = function ($status, $reason, $message, $helper = null, $account_id = null) use ($id, $mode) {
			return self::$stripe[$mode] = array(
				'row' => SiteValidations::row($id, $status, $reason, $message),
				'helper' => $helper,
				'account_id' => $account_id,
			);
		};
		if ($mode === 'live' && TestMode::site_wide()) {
			return $answer('skip', 'test_mode_site', 'This site\'s Stripe is all test mode (the debug setting), so its live key is not used.');
		}
		$suffix = $mode === 'test' ? '_test' : '';
		$publishable = self::setting('stripe_api_key' . $suffix);
		$secret = self::setting('stripe_api_pkey' . $suffix);
		if ($publishable === '' && $secret === '') {
			return $answer('skip', 'not_configured', $label . ' Stripe keys are not set.');
		}
		if ($publishable === '' || $secret === '') {
			return $answer('fail', 'half_configured', 'Only one of the two ' . strtolower($label) . ' Stripe keys is set; payments need both.');
		}
		if (strpos($secret, 'sk_org_') === 0) {
			return $answer('fail', 'org_key', 'The ' . strtolower($label) . ' secret key is an organization key (sk_org_). Use the account\'s own secret key or a restricted key.');
		}
		if ((strpos($secret, 'sk_' . $mode . '_') !== 0 && strpos($secret, 'rk_' . $mode . '_') !== 0)
				|| strpos($publishable, 'pk_' . $mode . '_') !== 0) {
			return $answer('fail', 'wrong_key_kind', 'The ' . strtolower($label) . ' keys are not ' . $mode . '-mode keys: the publishable key starts pk_' . $mode
				. '_ and the secret key sk_' . $mode . '_ or rk_' . $mode . '_.');
		}
		$helper = null;
		try {
			$helper = self::on_side($mode, function () { return new StripeHelper(); });
			if (!$helper->is_initialized()) {
				return $answer('skip', 'not_configured', $label . ' Stripe keys are not set.');
			}
			$account = self::on_side($mode, function () use ($helper) {
				$helper->settle_account();
				return $helper->get_stripe_client()->accounts->retrieve();
			});
		} catch (\Stripe\Exception\AuthenticationException $e) {
			return $answer('fail', 'key_refused', 'Stripe refused the ' . strtolower($label) . ' secret key: ' . $e->getMessage());
		} catch (\Stripe\Exception\PermissionException $e) {
			return $answer('warn', 'cannot_read_account', 'The ' . strtolower($label) . ' key opens, but may not read the account (a restricted key), so the account could not be named.', $helper);
		} catch (\Stripe\Exception\ApiConnectionException $e) {
			return $answer('fail', 'unreachable', 'Stripe could not be reached: ' . $e->getMessage());
		} catch (\Throwable $e) {
			// Any other refusal (a rate limit, a bad request, the helper's own)
			// is still this run's answer: the webhook and same_account checks
			// read it and do not ask Stripe again.
			return $answer('fail', 'error', 'Stripe answered: ' . $e->getMessage());
		}
		return $answer('pass', 'ok', 'Connected to Stripe account ' . $account->id . ' (' . $account->type . ', ' . $account->country . ').',
			$helper, (string)$account->id);
	}

	private static function stripe_webhook(string $mode): array {
		$id = 'stripe.' . $mode . '.webhook';
		$label = $mode === 'live' ? 'Live' : 'Test';
		$key = self::stripe($mode);
		$helper = $key['helper'];
		if ($helper === null) {
			$reason = in_array($key['row']['reason'], array('not_configured', 'test_mode_site'), true) ? $key['row']['reason'] : 'key_not_working';
			return SiteValidations::row($id, 'skip', $reason, $reason === 'key_not_working'
				? $label . ' webhook endpoint not checked: the ' . strtolower($label) . ' key does not work.'
				: $label . ' webhook endpoint not checked. ' . $key['row']['message']);
		}
		try {
			$report = self::on_side($mode, function () use ($helper) { return $helper->webhook_endpoint_report(); });
		} catch (\Stripe\Exception\AuthenticationException $e) {
			return SiteValidations::row($id, 'fail', 'key_refused', $label . ' webhook endpoint: Stripe refused the key: ' . $e->getMessage());
		} catch (\Stripe\Exception\ApiConnectionException $e) {
			return SiteValidations::row($id, 'fail', 'unreachable', $label . ' webhook endpoint: Stripe could not be reached: ' . $e->getMessage());
		}
		$notes = $report['notes'] ? ' ' . implode(' ', $report['notes']) : '';
		if ($report['ok']) {
			return SiteValidations::row($id, 'pass', 'ok',
				$label . ' webhook endpoint: ' . $report['url'] . ' is set up with every event this site needs.' . $notes);
		}
		$reason = (string)($report['codes'][0] ?? 'error');
		return SiteValidations::row($id, $reason === 'cannot_read_endpoints' ? 'warn' : 'fail', $reason,
			$label . ' webhook endpoint: ' . implode(' ', $report['problems']) . $notes,
			(array)($report['missing_events'] ?? array()));
	}

	private static function webhook_secrets(): array {
		$id = 'stripe.webhook_secrets';
		$live_key = self::setting('stripe_api_pkey') !== '';
		$test_key = self::setting('stripe_api_pkey_test') !== '';
		$secrets = array('live' => self::setting('stripe_endpoint_secret'), 'test' => self::setting('store_stripe_endpoint_secret_test'));

		$malformed = array();
		foreach ($secrets as $which => $secret) {
			if ($secret !== '' && strpos($secret, 'whsec_') !== 0) {
				$malformed[] = $which;
			}
		}
		if ($malformed) {
			return SiteValidations::row($id, 'fail', 'malformed', 'A saved signing secret does not start whsec_: ' . implode(', ', $malformed) . '.', $malformed);
		}
		if (TestMode::site_wide()) {
			if ($secrets['live'] !== '' || $secrets['test'] !== '') {
				return SiteValidations::row($id, 'pass', 'ok', 'Signing secret saved (this site\'s Stripe is all test mode: one endpoint, its secret in either field).');
			}
			return $test_key || $live_key
				? SiteValidations::row($id, 'fail', 'none_saved', 'No signing secret: every Stripe event is refused.')
				: SiteValidations::row($id, 'skip', 'not_configured', 'No Stripe keys are set.');
		}
		if (!$live_key && !$test_key) {
			return SiteValidations::row($id, 'skip', 'not_configured', 'No Stripe keys are set.');
		}
		$missing = array();
		if ($live_key && $secrets['live'] === '') {
			$missing[] = 'live';
		}
		if ($test_key && $secrets['test'] === '') {
			$missing[] = 'test';
		}
		if (!$missing) {
			return SiteValidations::row($id, 'pass', 'ok', 'A signing secret is saved for each mode whose key is set.');
		}
		if (in_array('live', $missing, true)) {
			return SiteValidations::row($id, 'fail', 'live_missing', 'No live signing secret: live payment events are refused.'
				. (in_array('test', $missing, true) ? ' No test signing secret either: events from superadmin test purchases are refused.' : ''), $missing);
		}
		return SiteValidations::row($id, 'warn', 'test_missing', 'No test signing secret: events from superadmin test purchases are refused.', $missing);
	}

	private static function same_account(): array {
		$id = 'stripe.same_account';
		$live = self::stripe('live')['account_id'];
		$test = self::stripe('test')['account_id'];
		if ($live === null || $test === null) {
			return SiteValidations::row($id, 'skip', 'not_checked', 'Needs both a working live key and a working test key that may read the account.');
		}
		if ($live !== $test) {
			return SiteValidations::row($id, 'warn', 'different_accounts',
				'The live key is account ' . $live . ' and the test key account ' . $test . ': test purchases go to another account than live ones.');
		}
		return SiteValidations::row($id, 'pass', 'ok', 'The live and test keys are the same Stripe account.');
	}

	private static function paypal(string $mode): array {
		$id = 'paypal.' . $mode . '.key';
		$label = $mode === 'live' ? 'Live' : 'Test';
		if ($mode === 'live' && TestMode::site_wide()) {
			return SiteValidations::row($id, 'skip', 'test_mode_site', 'This site is all test mode (the debug setting), so its live PayPal credentials are not used.');
		}
		$suffix = $mode === 'test' ? '_test' : '';
		$client_id = self::setting('paypal_api_key' . $suffix);
		$secret = self::setting('paypal_api_secret' . $suffix);
		if ($client_id === '' && $secret === '') {
			return SiteValidations::row($id, 'skip', 'not_configured', $label . ' PayPal credentials are not set.');
		}
		// Credentials kept while PayPal checkout is off are worth fixing, not urgent.
		$bad = (string)Globalvars::get_instance()->get_setting('use_paypal_checkout') ? 'fail' : 'warn';
		if ($client_id === '' || $secret === '') {
			return SiteValidations::row($id, $bad, 'half_configured', 'Only one of the ' . strtolower($label) . ' PayPal client ID and secret is set.');
		}
		$said = self::on_side($mode, function () {
			return (new PaypalHelper())->credentials_check();
		});
		if ($said['transport_error'] !== '' || $said['http_code'] === 0) {
			return SiteValidations::row($id, $bad, 'unreachable', 'PayPal could not be reached: ' . $said['transport_error']);
		}
		if ($said['http_code'] === 200) {
			return SiteValidations::row($id, 'pass', 'ok', $label . ' PayPal credentials are valid.');
		}
		if ($said['http_code'] === 401 || $said['error'] === 'invalid_client') {
			return SiteValidations::row($id, $bad, 'key_refused', 'PayPal refused the ' . strtolower($label) . ' client ID and secret'
				. ($mode === 'live' ? ' (sandbox credentials do not work live)' : ' (live credentials do not work in the sandbox)') . '.');
		}
		return SiteValidations::row($id, $bad, 'failed', 'PayPal answered HTTP ' . $said['http_code']
			. ($said['error'] !== '' ? ' (' . $said['error'] . ')' : '') . '.');
	}
}
