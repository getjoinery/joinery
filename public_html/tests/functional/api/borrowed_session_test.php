<?php
/**
 * An API key sent beside a browser's cookie.
 *
 * The API runs a key's request with the web session acting as the key's
 * account (SessionControl::set_api_user()). The browser whose cookie came along
 * is somebody else's, or nobody's, and two things must hold for it:
 *
 *  1. The cookie is worth afterwards what it was worth before, whichever way the
 *     request ended: a record read, a form definition (which asks for the
 *     account twice), an action that returns, and one that exits on its limit.
 *     Asked of a signed-out browser, of one signed in as another person, and of
 *     a client that sent no cookie and is given one by the answer.
 *  2. The browser owner's own second-factor confirmation is theirs alone. It
 *     does not confirm for the key's account (PasskeyCeremony::isStepUpOf()).
 *
 * Usage: php tests/run.php db --filter=api_borrowed_session
 *
 * @version 1.0
 */

/** @joinery-test
 * name: api_borrowed_session
 * tier: db
 * env: dev-only
 * needs: []
 */
require_once(__DIR__ . '/api_test_harness.php');

api_test_boot($argv);
require_once(PathHelper::getComposerAutoloadPath());
require_once(PathHelper::getIncludePath('logic/markdown_preview_logic.php'));

/** Who the cookie alone is signed in as: a user id, or null. */
function bs_who($jar) {
	$r = harness_request('GET', '/api/v1/auth/session',
		array('jar' => $jar, 'headers' => harness_csrf_header(harness_jar_csrf($jar))));
	return array('status' => $r['status'], 'user_id' => $r['json']['data']['user_id'] ?? null);
}

function bs_headers(array $made) {
	return key_headers($made['api_key']->get('apk_public_key'), $made['secret_key']);
}

try {
	$run = substr(md5(uniqid('', true)), 0, 6);
	$other = make_user('BsX' . $run);

	$signed_out = function () {
		$jar = harness_jar_new('bsout');
		harness_request('GET', '/login', array('jar' => $jar, 'accept' => 'text/html'));
		return $jar;
	};
	$signed_in = function () use ($other, $run) {
		$jar = harness_jar_new('bsin');
		harness_web_login($jar, $other->get('usr_email'), 'TestPassword_BsX' . $run);
		return $jar;
	};
	$preview = function ($jar, $owner, $read, $write) {
		return harness_request('POST', '/api/v1/action/markdown_preview',
			array('jar' => $jar, 'headers' => $write, 'body' => array('markdown' => 'x')))['status'];
	};
	$requests = array(
		'a record read' => array(200, function ($jar, $owner, $read) {
			return harness_request('GET', '/api/v1/User/' . $owner->key, array('jar' => $jar, 'headers' => $read))['status'];
		}),
		'a form definition' => array(200, function ($jar, $owner, $read) {
			return harness_request('GET', '/api/v1/form/account_edit', array('jar' => $jar, 'headers' => $read))['status'];
		}),
		'an action that returns' => array(200, $preview),
		// Last: it uses up the account's budget for the action.
		'an action that exits on its limit' => array(429, function ($jar, $owner, $read, $write) use ($preview) {
			for ($i = 0; $i < MARKDOWN_PREVIEW_RATE; $i++) {
				RequestLogger::log('markdown_preview', 'preview', true, array('user_id' => (int)$owner->key));
			}
			return $preview($jar, $owner, $read, $write);
		}),
	);

	$cases = array(
		'signed out' => array($signed_out, null),
		'signed in as somebody else' => array($signed_in, (int)$other->key),
		'new, with no cookie yet' => array(function () { return harness_jar_new('bsnew'); }, null),
	);
	foreach ($cases as $who => $case) {
		section('the browser is ' . $who);
		list($open, $expected) = $case;
		$owner = make_user('BsO' . $run);
		$read = bs_headers(make_machine_key($owner->key, 'borrowed read ' . $run, 1));
		$write = bs_headers(make_machine_key($owner->key, 'borrowed write ' . $run, 2));
		$jar = $open();
		foreach ($requests as $what => $request) {
			if ($who === 'new, with no cookie yet') { $jar = $open(); }
			$before = $who === 'new, with no cookie yet' ? array('user_id' => null) : bs_who($jar);
			$as_before = $before['user_id'] === null ? null : (int)$before['user_id'];
			$status = $request[1]($jar, $owner, $read, $write);
			$after = bs_who($jar);
			$as_after = $after['user_id'] === null ? null : (int)$after['user_id'];
			check($as_before === $expected && $status === $request[0] && $as_after === $expected,
				'after ' . $what . ' the cookie alone signs in ' . ($expected === null ? 'nobody' : 'the person it did before'),
				json_encode(array('before' => $before, 'status' => $status, 'after' => $after, 'key owner' => (int)$owner->key)));
		}
	}

	section('the browser owner\'s confirmation does not confirm for the key\'s account');
	$victim = make_user('BsV' . $run);
	$victim->enable_totp(\OTPHP\TOTP::generate(null, 20)->getSecret());
	$victim->generate_backup_codes();
	$stored = function () use ($victim) { return md5((string)(new User($victim->key, TRUE))->get('usr_totp_backup_codes')); };
	$codes_before = $stored();
	$victim_key = bs_headers(make_machine_key($victim->key, 'borrowed victim ' . $run, 3));
	$jar = $signed_in();
	$sid = harness_jar_cookie($jar, session_name());
	$confirm = function (User $account) use ($sid) {
		$m = new PasskeyCeremony(NULL);
		$m->set('pks_session_id', PasskeyCeremony::sessionKey($sid));
		$m->set('pks_kind', 'stepup');
		$m->set('pks_purpose', (string)(int)$account->key);
		$m->set('pks_expires_time', gmdate('Y-m-d H:i:s', time() + 3600));
		$m->save();
		harness_register_row('pks_passkey_ceremonies', 'pks_passkey_ceremony_id', (int)$m->key);
	};
	$new_codes = function () use ($jar, $victim_key) {
		$r = harness_request('POST', '/api/v1/action/security',
			array('jar' => $jar, 'headers' => $victim_key, 'body' => array('action' => 'regenerate_backup_codes')));
		return is_array($r['json']['data']['backup_codes'] ?? null) ? count($r['json']['data']['backup_codes']) : 0;
	};
	check($new_codes() === 0 && $stored() === $codes_before, 'with nothing confirmed, no new backup codes');
	$confirm($other);
	check($new_codes() === 0 && $stored() === $codes_before, 'nor with the browser owner\'s own confirmation');
	$confirm($victim);
	check($new_codes() > 0 && $stored() !== $codes_before, 'with the account\'s own, new codes: the two refusals above were the marker\'s');
} finally {
	harness_teardown_data();
}
harness_finish();
