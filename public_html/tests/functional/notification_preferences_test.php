<?php
/** @joinery-test
 * name: notification_preferences
 * tier: test-db
 * env: any
 * needs: []
 */
/**
 * The preferences pages show what a person actually gets, and one save turns
 * an alert off.
 *
 * Some alerts reach a person with no saved preference: a signal declared with
 * an `audience` (the incident alerts go to every superadmin) and a signal sent
 * only to the people it is about. The admin page once drew every box from saved
 * rows alone, so a superadmin receiving every incident email saw the incident
 * boxes unticked, and unticking saved nothing. What is pinned here:
 *
 *  - every declared audience is one Notify knows, and the superadmin alerts
 *    declare theirs;
 *  - with no saved row, a superadmin is shown on for an audience signal
 *    (email per default_email), an admin outside the audience is shown off,
 *    a pure opt-in signal is off, a signal sent only to the people it is about
 *    is on;
 *  - one save with the box unticked writes a muted row, and Notify honours it;
 *    a choice equal to the default writes no row, so an admin promoted into an
 *    audience later still gets its alerts;
 *  - a superadmin with no row is reached through the declared audience;
 *  - push follows the alert: on wherever the alert is on, until unticked;
 *  - a topic subscription belongs to someone who may follow the topic: a member
 *    cannot save one by any door, one kept by an admin who stepped down or was
 *    disabled delivers nothing, and a closed or disabled account gets nothing
 *    even when it is named.
 *
 * Run: php tests/run.php test-db --filter=notification_preferences
 *
 * @version 1.3 - a disabled account gets nothing, even when a signal names it
 * @version 1.2 - who may hold a topic subscription; closed accounts
 * @version 1.1 - each state carries push
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();

// Notify queues its emails against these; the test database copy may carry none.
harness_set_setting_mem('defaultemail', 'notify-prefs-test@dev.getjoinery.com');
harness_set_setting_mem('defaultemailname', 'Notification preferences test');

$db = DbConnector::get_instance()->get_db_link();

$make_user = function ($label, $permission) {
	$u = new User(NULL);
	$u->set('usr_first_name', 'HarnessTest');
	$u->set('usr_last_name', 'NotifyPrefs');
	$u->set('usr_email', harness_fixture_email('np_' . $label . '_' . LibraryFunctions::random_string(4)));
	$u->set('usr_password', User::GeneratePassword('TestPassword_notify'));
	$u->set('usr_permission', $permission);
	$u->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
	$u->save();
	$u->load();
	harness_register_user($u);
	return $u;
};

try {
	$signals = Notify::notifiable_signals();

	// ------------------------------------------------------------------
	section('Declared audiences');

	$unknown = array();
	foreach ($signals as $name => $meta) {
		if (isset($meta['notify']['audience']) && Notify::audience_ids($meta['notify']['audience']) === null) {
			$unknown[] = $name . ' => ' . $meta['notify']['audience'];
		}
	}
	check(!$unknown, 'every declared audience is one Notify knows', json_encode($unknown));

	$superadmin_signals = array('secret.unreadable', 'site.outbound_transfer_high', 'incident.opened', 'incident.opened_critical');
	$present = array_values(array_intersect($superadmin_signals, array_keys($signals)));
	$undeclared = array_values(array_filter($present, function ($name) use ($signals) {
		return ($signals[$name]['notify']['audience'] ?? '') !== 'superadmins';
	}));
	check(in_array('secret.unreadable', $present, true) && !$undeclared,
		'the superadmin alerts declare audience superadmins', 'present: ' . json_encode($present) . ' undeclared: ' . json_encode($undeclared));

	// An audience signal that emails by default, and one that does not.
	$emailing = 'secret.unreadable';
	$quiet    = null;
	foreach ($signals as $name => $meta) {
		if (isset($meta['notify']['audience']) && empty($meta['notify']['default_email'])) { $quiet = $name; break; }
	}
	$opt_in = null;
	$about  = null;
	foreach ($signals as $name => $meta) {
		$n = $meta['notify'];
		if ($opt_in === null && !empty($n['supports_topic']) && !isset($n['audience'])) $opt_in = $name;
		if ($about === null && empty($n['supports_topic'])) $about = $name;
	}

	$super   = $make_user('super', 10);
	$super2  = $make_user('super2', 10);
	$admin   = $make_user('admin', 5);

	// ------------------------------------------------------------------
	section('With no saved row, the page shows what delivery does');

	$s = Notify::preference_states((int)$super->key, $signals);
	$a = Notify::preference_states((int)$admin->key, $signals);

	check($s[$emailing] === array('subscribed' => true, 'email' => true, 'push' => true),
		'a superadmin is shown on, with email, for ' . $emailing, json_encode($s[$emailing]));
	if ($quiet !== null) {
		check($s[$quiet] === array('subscribed' => true, 'email' => false, 'push' => true),
			'and on, without email, for ' . $quiet . ' (no default_email)', json_encode($s[$quiet]));
	} else {
		harness_skip('an audience signal without default_email', 'none declared here');
	}
	check($a[$emailing] === array('subscribed' => false, 'email' => false, 'push' => false),
		'a permission-5 admin is outside the audience and shown off', json_encode($a[$emailing]));
	if ($opt_in !== null) {
		check($s[$opt_in] === array('subscribed' => false, 'email' => false, 'push' => false),
			'a pure opt-in signal (' . $opt_in . ') is off', json_encode($s[$opt_in]));
	} else {
		harness_skip('a pure opt-in signal', 'none declared here');
	}
	if ($about !== null) {
		$expect = array('subscribed' => true, 'email' => !empty($signals[$about]['notify']['default_email']), 'push' => true);
		check($a[$about] === $expect,
			'a signal sent only to the people it is about (' . $about . ') is on, email per default_email', json_encode($a[$about]));
	} else {
		harness_skip('a signal sent only to the people it is about', 'none active here');
	}

	// ------------------------------------------------------------------
	section('One save turns an alert off; a default choice writes nothing');

	// The superadmin submits the form with every box unticked.
	Notify::save_preferences((int)$super->key, $signals, array(), array());
	$row = NotificationPreference::get_for((int)$super->key, $emailing);
	check($row && !$row->get('ntp_subscribed') && !$row->get('ntp_email_enabled'),
		'unticking ' . $emailing . ' once writes a muted row');
	if ($opt_in !== null) {
		check(NotificationPreference::get_for((int)$super->key, $opt_in) === null,
			'an opt-in signal left off writes no row');
	}
	$s = Notify::preference_states((int)$super->key, $signals);
	check($s[$emailing]['subscribed'] === false, 'and the page then shows it off');

	// The permission-5 admin saves the same: off is already their default.
	Notify::save_preferences((int)$admin->key, $signals, array(), array());
	check(NotificationPreference::get_for((int)$admin->key, $emailing) === null,
		'an admin outside the audience who leaves it off writes no row, so a later promotion still reaches them');

	// The second superadmin ticks what they already get: nothing to write.
	$s2 = Notify::preference_states((int)$super2->key, $signals);
	$ticked = array_keys(array_filter($s2, function ($st) { return $st['subscribed']; }));
	$emails = array_keys(array_filter($s2, function ($st) { return $st['email']; }));
	$pushes = array_keys(array_filter($s2, function ($st) { return $st['push']; }));
	Notify::save_preferences((int)$super2->key, $signals, $ticked, $emails, $pushes);
	$rows = (int)$db->query('SELECT count(*) FROM ntp_notification_preferences WHERE ntp_usr_user_id = ' . (int)$super2->key)->fetchColumn();
	check($rows === 0, 'saving the page unchanged writes no rows', $rows . ' rows');

	// ------------------------------------------------------------------
	section('Delivery reads the same declaration');

	$marker  = 'HarnessTest notify prefs ' . LibraryFunctions::random_string(6);
	$payload = array();
	foreach (array_keys($signals[$emailing]['payload'] ?? array()) as $field) {
		$payload[$field] = $marker;
	}
	$like = '%' . $marker . '%';
	SignalBus::dispatch($emailing, $payload);

	$ntf = $db->prepare('SELECT ntf_usr_user_id FROM ntf_notifications WHERE ntf_title LIKE ?');
	$ntf->execute(array($like));
	$ntf_users = array_map('intval', $ntf->fetchAll(PDO::FETCH_COLUMN));
	$equ = $db->prepare('SELECT equ_queued_email_id, equ_subject FROM equ_queued_emails WHERE equ_subject LIKE ?');
	$equ->execute(array($like));
	$equ_rows = $equ->fetchAll(PDO::FETCH_ASSOC);
	$db->prepare('DELETE FROM ntf_notifications WHERE ntf_title LIKE ?')->execute(array($like));
	foreach ($equ_rows as $r) { harness_register_model('QueuedEmail', (int)$r['equ_queued_email_id']); }

	$emailed = function (User $u) use ($equ_rows) {
		foreach ($equ_rows as $r) {
			if (stripos($r['equ_subject'], (string)$u->get('usr_email')) !== false) return true;
		}
		return false;
	};
	check(in_array((int)$super2->key, $ntf_users, true) && $emailed($super2),
		'a superadmin with no row gets the bell and the email, by the declared audience', json_encode($ntf_users));
	check(!in_array((int)$super->key, $ntf_users, true) && !$emailed($super),
		'the superadmin who unticked it once gets nothing');
	check(!in_array((int)$admin->key, $ntf_users, true) && !$emailed($admin),
		'an admin outside the audience gets nothing');

	// ------------------------------------------------------------------
	section('A topic subscription is for someone who may follow it');

	$topics = array_keys(array_filter($signals, function ($m) { return !empty($m['notify']['supports_topic']); }));
	$topic  = 'account.signup';
	$follow = function (User $u, string $name, $subscribed) {
		$p = new NotificationPreference(NULL);
		$p->set('ntp_usr_user_id', (int)$u->key);
		$p->set('ntp_signal_name', $name);
		if ($subscribed !== null) $p->set('ntp_subscribed', $subscribed);
		$p->set('ntp_email_enabled', true);
		try { $p->save(); } catch (DisplayableUserException $e) { return $e->getMessage(); }
		return 'saved';
	};
	$names_admin_page = array();
	foreach ($topics as $name) {
		$link = (string)($signals[$name]['notify']['link_template'] ?? '');
		if (!preg_match('~^/(admin|plugins/[a-z_]+/admin)/|^\{(link|post_url)\}$~', $link)) $names_admin_page[] = $name . ' ' . $link;
	}
	check(!$names_admin_page, 'every topic is an admin\'s alert, linking to where admins act on it', json_encode($names_admin_page));

	$member = $make_user('member', 0);
	$refusal = 'Only an admin account can follow this alert.';
	check($follow($member, $topic, true) === $refusal && $follow($member, $topic, null) === $refusal && $follow($member, $topic, '1') === $refusal,
		'a member cannot subscribe to a topic');
	check(NotificationPreference::get_for((int)$member->key, $topic) === null, 'and no row is left behind');
	check($follow($member, $topic, false) === 'saved', 'muting one is still theirs to do');
	if ($about !== null) {
		check($follow($member, $about, true) === 'saved', 'and so is a signal sent to the people it is about');
	}

	$stays   = $make_user('stays', 5);
	$steps   = $make_user('steps', 5);
	$blocked = $make_user('blocked', 5);
	$closed  = $make_user('closed', 5);
	$saved = array();
	foreach (array($stays, $steps, $blocked, $closed) as $u) { $saved[] = $follow($u, $topic, true); }
	check(array_unique($saved) === array('saved'), 'admins subscribe', json_encode($saved));
	$steps->set('usr_permission', 0);
	$steps->save();
	$blocked->set('usr_is_disabled', true);
	$blocked->save();
	$closed->soft_delete();

	/** Who one dispatch reached, by the bell and by email. */
	$reached = function (string $signal, array $extra) use ($db, $signals) {
		$marker  = 'HarnessTest notify prefs ' . LibraryFunctions::random_string(8);
		$payload = $extra;
		foreach (array_keys($signals[$signal]['payload'] ?? array()) as $field) {
			if (!isset($payload[$field]) && $field !== 'source_user_id' && $field !== 'recipients') $payload[$field] = $marker;
		}
		SignalBus::dispatch($signal, $payload);
		$like = '%' . $marker . '%';
		$q = $db->prepare('SELECT ntf_usr_user_id FROM ntf_notifications WHERE ntf_title LIKE ?');
		$q->execute(array($like));
		$bell = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
		$db->prepare('DELETE FROM ntf_notifications WHERE ntf_title LIKE ?')->execute(array($like));
		$q = $db->prepare('SELECT equ_queued_email_id, equ_subject FROM equ_queued_emails WHERE equ_subject LIKE ?');
		$q->execute(array($like));
		$mail = array();
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
			harness_register_model('QueuedEmail', (int)$r['equ_queued_email_id']);
			$mail[] = strtolower((string)$r['equ_subject']); // a test's mail is redirected; its subject names who it was for
		}
		return array($bell, $mail);
	};
	list($bell, $mail) = $reached($topic, array());
	$got = function (User $u) use (&$bell, &$mail) {
		return array(in_array((int)$u->key, $bell, true), strpos(implode(' ', $mail), strtolower((string)$u->get('usr_email'))) !== false);
	};
	check($got($stays) === array(true, true), 'an admin who follows it hears', json_encode(array($bell, $mail)));
	check($got($steps) === array(false, false), 'one who has stepped down to member does not');
	check($got($blocked) === array(false, false), 'nor one whose account is disabled');
	check($got($closed) === array(false, false), 'nor one whose account is closed');

	// ------------------------------------------------------------------
	section('A closed or disabled account gets nothing, even when it is named');
	if ($about !== null) {
		list($bell, $mail) = $reached($about, array('recipients' => array((int)$member->key, (int)$steps->key, (int)$closed->key, (int)$blocked->key)));
		check($got($member) === array(true, true) && $got($steps)[0], 'the members a signal names hear it', json_encode(array($about, $bell, $mail)));
		check($got($closed) === array(false, false), 'the closed account does not');
		check($got($blocked) === array(false, false), 'nor does the disabled one');
	} else {
		harness_skip('a signal that names its people', 'none active here');
	}
} catch (\Throwable $e) {
	check(false, 'suite ran without an exception', get_class($e) . ': ' . $e->getMessage()
		. ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
