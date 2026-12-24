<?php
/** @joinery-test
 * name: mailing_list_sync
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/plugins/email_lists/includes/MailingListSync.php, public_html/plugins/email_lists/data/mailing_lists_class.php, public_html/plugins/email_lists/data/mailing_list_registrants_class.php]
 */
/**
 * MailingListSync: which side is right about one subscriber.
 *
 * Someone who left here is off the list at the time they left. When the
 * provider could not be reached then, the next sync tells it again; it never
 * reads the provider's stale "subscribed" as a new subscription. The side that
 * changed last wins, compared as times (the provider writes 2026-12-22T18:00:00+00:00,
 * the site 2026-12-22 18:00:00); where that cannot be told, unsubscribed wins.
 *
 * The provider here is a stand-in that writes down what it is told. No network.
 *
 * Run: php plugins/email_lists/tests/mailing_list_sync_test.php
 *
 * @version 1.0
 */

if (php_sapi_name() !== 'cli') { echo "This test must be run from the command line.\n"; exit(1); }

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();
harness_set_setting_mem('mailing_list_provider', '');   // the list's own pushes go nowhere
harness_set_setting_mem('email_dry_run', '1');

class MlsRecordingProvider {
	public $told = array();
	public static function getKey(): string { return 'harness'; }
	public static function getLabel(): string { return 'Harness'; }
	public function subscribe($list, $email, $first, $last) { $this->told[] = 'subscribe'; return 'x'; }
	public function unsubscribe($list, $email) { $this->told[] = 'unsubscribe'; return true; }
}

$run = bin2hex(random_bytes(3));
$list = new MailingList(NULL);
$list->set('mlt_name', harness_fixture_name('sync'));
$list->set('mlt_link', 'harnesstest-sync-' . $run);
$list->set('mlt_is_active', true);
$list->save();
$list->load();
harness_register_model('MailingList', $list->key);

$n = 0;
/** A person on the list since $changed, or who left it then. */
$person = function (?string $state, string $changed = '') use ($list, &$n): User {
	$user = make_user('Mls' . (++$n));
	if ($state !== null) {
		$list->add_registrant($user->key, array('source' => MailingListRegistrant::SOURCE_ADMIN));
		$row = $list->is_user_in_list($user->key);
		harness_register_model('MailingListRegistrant', $row->key);
		if ($state === 'left') {
			$list->remove_registrant($user->key);
		}
		$db = DbConnector::get_instance()->get_db_link();
		$db->prepare('UPDATE mlr_mailing_list_registrants SET mlr_change_time = ?, mlr_delete_time = CASE WHEN mlr_delete_time IS NULL THEN NULL ELSE ?::timestamp END
			WHERE mlr_mailing_list_registrant_id = ?')->execute(array($changed, $changed, $row->key));
	}
	return $user;
};
$reconcile = new ReflectionMethod('MailingListSync', 'reconcile');
/** What the sync did about $user when the provider says $status since $when: [what the provider was told, on the list here now, its words] */
$sync = function (User $user, string $status, ?string $when, bool $test = false) use ($list, $reconcile): array {
	$provider = new MlsRecordingProvider();
	$words = $reconcile->invoke(null, $provider, $list, 'L1', array('email' => $user->get('usr_email'), 'status' => $status, 'last_changed' => $when), $test);
	if ($row = $list->is_user_in_list($user->key, true)) {
		harness_register_model('MailingListRegistrant', $row->key);
	}
	return array($provider->told, (bool)$list->is_user_in_list($user->key), (string)$words);
};

section('Someone who left while the provider could not be reached');
$left = $person('left', '2026-12-10 09:00:00');
$got = $sync($left, 'subscribed', '2026-11-01T10:00:00+00:00', true);
check($got[0] === array() && $got[1] === false && strpos($got[2], 'provider set to unsubscribed') !== false, 'a dry run says the provider will be told', json_encode($got));
$got = $sync($left, 'subscribed', '2026-11-01T10:00:00+00:00');
check($got[0] === array('unsubscribe') && $got[1] === false, 'the provider is told again, and they stay off the list', json_encode($got));
$got = $sync($left, 'unsubscribed', '2026-12-10T09:05:00+00:00');
check($got[0] === array() && $got[1] === false, 'once both agree there is nothing to do', json_encode($got));

section('The side that changed last wins');
$got = $sync($person('left', '2026-12-10 09:00:00'), 'subscribed', '2026-12-11T10:00:00+00:00');
check($got[0] === array() && $got[1] === true, 'subscribed again at the provider after leaving: on the list', json_encode($got));
$got = $sync($person('on', '2026-12-10 09:00:00'), 'unsubscribed', '2026-12-11T10:00:00+00:00');
check($got[0] === array() && $got[1] === false, 'unsubscribed at the provider after subscribing here: off the list', json_encode($got));
$got = $sync($person('on', '2026-12-12 09:00:00'), 'unsubscribed', '2026-12-11T10:00:00+00:00');
check($got[0] === array('subscribe') && $got[1] === true, 'subscribed again here after that: the provider is told', json_encode($got));
$got = $sync($person(null), 'subscribed', '2026-12-11T10:00:00+00:00');
check($got[0] === array() && $got[1] === true, 'someone who never chose here is taken from the provider', json_encode($got));
$got = $sync($person(null), 'unsubscribed', '2026-12-11T10:00:00+00:00');
check($got[0] === array() && $got[1] === false, 'or left alone when the provider has them unsubscribed', json_encode($got));

section('On the same day, by the clock');
$got = $sync($person('on', '2026-12-11 18:00:00'), 'unsubscribed', '2026-12-11T10:00:00+00:00');
check($got[0] === array('subscribe') && $got[1] === true, 'subscribed here at 18:00, unsubscribed there at 10:00: subscribed', json_encode($got));
$got = $sync($person('left', '2026-12-11 18:00:00'), 'subscribed', '2026-12-11T10:00:00+00:00');
check($got[0] === array('unsubscribe') && $got[1] === false, 'left here at 18:00, subscribed there at 10:00: unsubscribed', json_encode($got));
$got = $sync($person('left', '2026-12-11 18:00:00'), 'subscribed', '2026-12-11T14:30:00-05:00');
check($got[0] === array() && $got[1] === true, 'the provider\'s offset from UTC is read: 14:30 at -05:00 is after 18:00', json_encode($got));

section('When it cannot be told, unsubscribed wins');
$got = $sync($person('left', '2026-12-11 18:00:00'), 'subscribed', null);
check($got[0] === array('unsubscribe') && $got[1] === false, 'left here, no time from the provider', json_encode($got));
$got = $sync($person('on', '2026-12-11 18:00:00'), 'unsubscribed', null);
check($got[0] === array() && $got[1] === false, 'on the list here, unsubscribed there at no known time', json_encode($got));
$got = $sync($person('left', '2026-12-11 18:00:00'), 'subscribed', '2026-12-11T18:00:00+00:00');
check($got[0] === array('unsubscribe') && $got[1] === false, 'the same second: they stay off', json_encode($got));
$got = $sync($person('on', '2026-12-11 18:00:00'), 'unsubscribed', '2026-12-11T18:00:00+00:00');
check($got[0] === array() && $got[1] === false, 'and come off', json_encode($got));

section('An address that bounced at the provider');
$dead = $person('on', '2026-12-10 09:00:00');
$got = $sync($dead, 'bounced', '2026-12-11T10:00:00+00:00', true);
check(strpos($got[2], 'address bounces') !== false && RefusedAddress::of($dead->get('usr_email')) === null, 'a dry run says so and keeps nothing', json_encode($got));
$got = $sync($dead, 'bounced', '2026-12-11T10:00:00+00:00');
$row = RefusedAddress::of($dead->get('usr_email'));
harness_register_model('RefusedAddress', $row->key);
check($got[1] === true && $row->get('rfa_provider') === 'harness' && $row->get('rfa_reason') === 'bounced'
	&& substr((string)$row->get('rfa_refused_time'), 0, 19) === '2026-12-11 10:00:00', 'it is kept as refused since then', json_encode($got));
check($sync($dead, 'bounced', '2026-12-11T10:00:00+00:00')[2] === '', 'the next sync has nothing new to say');
$sync($dead, 'subscribed', '2026-12-10T10:00:00+00:00');
check(RefusedAddress::of($dead->get('usr_email')) !== null, 'another list there that has had the address since before the bounce clears nothing');
$account = new User($dead->key, TRUE);
check($account->get('usr_is_activated') && (bool)$account->get('usr_email_is_verified') === (bool)$dead->get('usr_email_is_verified'), 'and the person can still sign in');
$got = $sync($dead, 'subscribed', '2026-12-12T10:00:00+00:00');
check(RefusedAddress::of($dead->get('usr_email')) === null && strpos($got[2], 'no longer bounces') !== false, 'subscribed there again: mail goes to it', json_encode($got));

harness_finish();
