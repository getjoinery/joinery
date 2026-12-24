<?php
/** @joinery-test
 * name: email_queue
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * Email::queue() — the one place an audience becomes erc_email_recipients rows
 * (specs/group_sends_one_row.md §3.1, §3.2, §3.4).
 *
 *  - add groups union, remove groups subtract, ids de-duplicate;
 *  - a user already on the email is not written twice, a user with no row is
 *    skipped, the count is what the email has after expansion;
 *  - status and scheduled time move only when there is someone to send to;
 *  - a mailing-list email expands its subscribers;
 *  - a closed account is on no campaign: not counted, not queued, not sent to;
 *    nor is a disabled one, which keeps its subscription;
 *  - the core `user` provider is an audience of one, absent from the picker;
 *  - MultiEmail's recipient_group filter matches the add side only.
 *
 * Run: php tests/run.php db --filter=email_queue
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/RecipientGroupProviderRegistry.php'));

/** A provider whose audiences are whatever the test says they are. */
class HarnessFakeRecipientProvider implements RecipientGroupProvider {
	public static $audiences = array();
	public function key(): string { return 'harness_fake'; }
	public function label(): string { return 'Harness fake'; }
	public function options(): array { return array(); }
	public function resolve(int $reference_id): array { return self::$audiences[$reference_id] ?? array(); }
	public function reference_label(int $reference_id): string { return 'Fake #' . $reference_id; }
}
RecipientGroupProviderRegistry::register(new HarnessFakeRecipientProvider());

function eq_make_email($label) {
	$email = new Email(NULL);
	$email->set('eml_subject', harness_fixture_name($label . ' ' . bin2hex(random_bytes(3))));
	$email->set('eml_message_html', '<p>body</p>');
	$email->set('eml_message_plain', 'body');
	$email->set('eml_status', Email::EMAIL_CREATED);
	$email->save();
	$email->load();
	harness_register_model('Email', $email->key);
	return $email;
}

function eq_recipient_ids($email) {
	$ids = array();
	foreach (new MultiEmailRecipient(array('email_id' => $email->key)) as $r) {
		$ids[] = (int)$r->get('erc_usr_user_id');
	}
	sort($ids);
	return $ids;
}

try {

	$a = make_user('EqA');
	$b = make_user('EqB');
	$c = make_user('EqC');
	$ida = (int)$a->key; $idb = (int)$b->key; $idc = (int)$c->key;
	HarnessFakeRecipientProvider::$audiences = array(
		1 => array($ida, $idb, $idc, $idb),   // a duplicate inside one group
		2 => array($idc),
		3 => array(),
	);

	section('Expansion: add, remove, de-duplicate');
	$email = eq_make_email('Expand');
	$email->add_recipient_group('harness_fake', 1);
	$email->add_recipient_group('harness_fake', 2, 'remove');
	$email->add_recipient_group('user', $b->key);          // B twice across groups
	$email->add_recipient_group('user', 2147483000);       // no such user: skipped

	$resolved = $email->resolve_recipient_user_ids();
	sort($resolved);
	$expected = array($ida, $idb, 2147483000); sort($expected);
	check($resolved === $expected, 'resolve: A and B stay, C is removed, the unknown id is still an id', json_encode($resolved));
	check(!in_array($idc, $resolved, true), 'the remove group subtracts C');

	// An audience that cannot be found refuses the email: skipping a remove
	// group would mail the people who were to be left out.
	foreach (array('remove', 'add') as $how) {
		$gone = eq_make_email('Gone' . $how);
		$gone->add_recipient_group('harness_fake', 1);
		$gone->add_recipient_group('hts_no_such_audience', 2, $how);
		$refused = false;
		try { $gone->queue(); } catch (CampaignRefusedException $e) { $refused = strpos($e->getMessage(), 'hts_no_such_audience') !== false; }
		check($refused && (new MultiEmailRecipient(array('erc_eml_email_id' => $gone->key)))->count() === 0,
			"an email with an unknown audience to {$how} is refused, naming it, and gets no recipients");
	}

	$n = $email->queue();
	check($n === 2, 'queue() returns the recipients on the email', "got $n");
	$expected = array($ida, $idb); sort($expected);
	check(eq_recipient_ids($email) === $expected, 'one erc row each for A and B, none for C or the unknown id', json_encode(eq_recipient_ids($email)));
	$email->load();
	check((int)$email->get('eml_status') === Email::EMAIL_QUEUED, 'status is QUEUED');
	check($email->get('eml_scheduled_time') !== null && $email->get('eml_scheduled_time') !== '', 'scheduled time is stamped');
	check((int)$email->get('eml_status') !== Email::EMAIL_SENT, 'queue() never marks the email sent');
	$sent = count(new MultiEmailRecipient(array('email_id' => $email->key, 'sent' => true)));
	check($sent === 0, 'no recipient is marked sent by queueing', "sent=$sent");

	section('Queueing twice');
	$n2 = $email->queue();
	check($n2 === 2, 'a second queue() reports the same audience', "got $n2");
	check(count(eq_recipient_ids($email)) === 2, 'and writes no second row for anyone');

	section('Nobody to send to');
	$empty = eq_make_email('Empty');
	$empty->add_recipient_group('harness_fake', 3);
	$n0 = $empty->queue();
	$empty->load();
	check($n0 === 0, 'queue() returns 0 for an empty audience', "got $n0");
	check((int)$empty->get('eml_status') === Email::EMAIL_CREATED, 'status is left as it was');
	check($empty->get('eml_scheduled_time') === null || $empty->get('eml_scheduled_time') === '', 'no scheduled time is stamped');
	check(count(eq_recipient_ids($empty)) === 0, 'no recipient rows');

	section('Mailing list email');
	$list = new MailingList(NULL);
	$list->set('mlt_name', harness_fixture_name('queue list ' . bin2hex(random_bytes(3))));
	$list->set('mlt_link', 'harnesstest-queue-' . bin2hex(random_bytes(3)));
	$list->set('mlt_is_active', true);
	$list->save();
	$list->load();
	harness_register_model('MailingList', $list->key);
	foreach (array($a, $c) as $u) {
		$list->add_registrant($u->key, array('source' => MailingListRegistrant::SOURCE_ADMIN));
		harness_register_model('MailingListRegistrant', $list->is_user_in_list($u->key)->key);
	}
	$list_email = eq_make_email('List');
	$list_email->set('eml_mlt_mailing_list_id', $list->key);
	$list_email->save();
	$nl = $list_email->queue();
	$expected = array($ida, $idc); sort($expected);
	check($nl === 2, 'a mailing-list email queues to its subscribers', "got $nl");
	check(eq_recipient_ids($list_email) === $expected, 'the subscribers are the recipients', json_encode(eq_recipient_ids($list_email)));

	section('A closed account gets no campaign');
	$d = make_user('EqD');
	$e = make_user('EqE');
	foreach (array($d, $e) as $u) {
		$list->add_registrant($u->key, array('source' => MailingListRegistrant::SOURCE_ADMIN));
		harness_register_model('MailingListRegistrant', $list->is_user_in_list($u->key)->key);
	}
	HarnessFakeRecipientProvider::$audiences[4] = array($ida, (int)$d->key, (int)$e->key);
	$d->soft_delete();
	check($list->count_subscribed_users() === 3 && !in_array((int)$d->key, array_map('intval', $list->get_subscribed_users('array')), true),
		'the list counts its subscribers without it', (string)$list->count_subscribed_users());
	$to_list = eq_make_email('ClosedList');
	$to_list->set('eml_mlt_mailing_list_id', $list->key);
	$to_list->save();
	check($to_list->queue() === 3 && !in_array((int)$d->key, eq_recipient_ids($to_list), true), 'a list campaign is not queued to it', json_encode(eq_recipient_ids($to_list)));
	$to_group = eq_make_email('ClosedGroup');
	$to_group->add_recipient_group('harness_fake', 4);
	$ng = $to_group->queue();
	check($ng === 2 && !in_array((int)$d->key, eq_recipient_ids($to_group), true), 'nor a group campaign, and the count says 2', "got $ng: " . json_encode(eq_recipient_ids($to_group)));

	// Closed after the campaign was queued.
	$e->soft_delete();
	$to = array();
	EmailSender::$capture = function ($template, $address) use (&$to) { $to[] = $address; return true; };
	harness_defer(function () { EmailSender::$capture = null; });
	$with_template = function (Email $campaign) {
		$campaign->set('eml_message_template_html', 'blank_template');
		$campaign->save();
		return $campaign;
	};
	$r = CampaignSender::send_email($with_template($to_group));
	check($r === array('sent' => 1, 'failed' => 0, 'skipped' => 1), 'closed since it was queued: a group campaign skips it at send time', json_encode($r));
	$r = CampaignSender::send_email($with_template($to_list));
	check($r === array('sent' => 2, 'failed' => 0, 'skipped' => 1), 'and so does a list campaign', json_encode($r));
	check(!in_array(strtolower((string)$e->get('usr_email')), array_map('strtolower', $to), true) && count($to) === 3, 'nothing was sent to its address', count($to) . ' sent');
	$status = array();
	foreach (new MultiEmailRecipient(array('email_id' => $to_group->key)) as $row) { $status[(int)$row->get('erc_usr_user_id')] = (int)$row->get('erc_status'); }
	check(($status[(int)$e->key] ?? null) === EmailRecipient::UNSUBSCRIBED, 'its line on the campaign is not left waiting');

	section('A disabled account gets no campaign');
	$f = make_user('EqF');
	$g = make_user('EqG');
	foreach (array($f, $g) as $u) {
		$list->add_registrant($u->key, array('source' => MailingListRegistrant::SOURCE_ADMIN));
		harness_register_model('MailingListRegistrant', $list->is_user_in_list($u->key)->key);
	}
	HarnessFakeRecipientProvider::$audiences[5] = array($ida, (int)$f->key, (int)$g->key);
	$disable = function (User $u) { $u->set('usr_is_disabled', true); $u->save(); };
	$disable($f);
	check($list->count_subscribed_users() === 3 && !in_array((int)$f->key, array_map('intval', $list->get_subscribed_users('array')), true),
		'the list counts its subscribers without it', (string)$list->count_subscribed_users());
	check($list->is_consented($f->key), 'but it stays subscribed');
	$to_list = eq_make_email('DisabledList');
	$to_list->set('eml_mlt_mailing_list_id', $list->key);
	$to_list->save();
	check($to_list->queue() === 3 && !in_array((int)$f->key, eq_recipient_ids($to_list), true), 'a list campaign is not queued to it', json_encode(eq_recipient_ids($to_list)));
	$to_group = eq_make_email('DisabledGroup');
	$to_group->add_recipient_group('harness_fake', 5);
	$ng = $to_group->queue();
	check($ng === 2 && !in_array((int)$f->key, eq_recipient_ids($to_group), true), 'nor a group campaign', "got $ng: " . json_encode(eq_recipient_ids($to_group)));
	// Someone on the campaign with no account is asked nothing about one.
	$bare = new EmailRecipient(NULL);
	$bare->set('erc_email', 'eq-bare-' . getmypid() . '@example.com');
	$bare->set('erc_name', 'Bare');
	$bare->set('erc_eml_email_id', $to_group->key);
	$bare->save();
	$disable($g);
	$to = array();
	$r = CampaignSender::send_email($with_template($to_group));
	check($r === array('sent' => 2, 'failed' => 0, 'skipped' => 1), 'disabled since it was queued: skipped at send time', json_encode($r));
	$sent_to = array_map('strtolower', $to);
	check(!in_array(strtolower((string)$g->get('usr_email')), $sent_to, true), 'nothing was sent to its address', json_encode($sent_to));
	check(in_array(strtolower((string)$bare->get('erc_email')), $sent_to, true), 'and a recipient without an account is sent to as before');

	section('An address the email service refuses gets no campaign');
	$h = make_user('EqH');
	$list->add_registrant($h->key, array('source' => MailingListRegistrant::SOURCE_ADMIN));
	harness_register_model('MailingListRegistrant', $list->is_user_in_list($h->key)->key);
	HarnessFakeRecipientProvider::$audiences[6] = array($ida, (int)$h->key);
	RefusedAddress::note((string)$h->get('usr_email'), 'harness', RefusedAddress::BOUNCED, '2026-11-14 08:00:00', '550 no such user');
	harness_register_model('RefusedAddress', RefusedAddress::of($h->get('usr_email'))->key);
	$line = function (Email $campaign, User $user): EmailRecipient {
		return (new MultiEmailRecipient(array('email_id' => $campaign->key, 'user_id' => (int)$user->key)))->first();
	};
	$mark = function (Email $campaign) use ($with_template): Email { $campaign->queue(); return $with_template($campaign); };
	$group = eq_make_email('RefusedGroup');
	$group->add_recipient_group('harness_fake', 6);
	check(Email::audience_text($group->count_audience(array($ida, (int)$h->key))) === '1 (1 more can\'t be reached)', 'the campaign page counts them apart',
		json_encode($group->count_audience(array($ida, (int)$h->key))));
	$notice = eq_make_email('RefusedNotice');
	$notice->set('eml_type', Email::TYPE_TRANSACTIONAL);
	$notice->add_recipient_group('harness_fake', 6);
	$to_list = eq_make_email('RefusedList');
	$to_list->set('eml_mlt_mailing_list_id', $list->key);
	$to_list->save();
	foreach (array('an announcement' => $group, 'a service notice' => $notice, 'a list campaign' => $to_list) as $what => $campaign) {
		$to = array();
		$r = CampaignSender::send_email($mark($campaign));
		check($r['skipped'] === 1 && $r['sent'] >= 1 && !in_array(strtolower((string)$h->get('usr_email')), array_map('strtolower', $to), true), "$what skips it", json_encode($r));
		check($line($campaign, $h)->status_text() === 'Not sent: the address bounced on Nov 14, 2026', 'and its page says why', $line($campaign, $h)->status_text());
	}
	check($line($group, $a)->status_text() === 'Sent', 'the others read Sent', $line($group, $a)->status_text());
	RefusedAddress::note((string)$a->get('usr_email'), 'harness', RefusedAddress::COMPLAINED, gmdate('Y-m-d H:i:s', time() + 60));
	harness_register_model('RefusedAddress', RefusedAddress::of($a->get('usr_email'))->key);
	check(strpos($line($group, $a)->status_text(), 'Sent, then the person reported our mail as spam on ') === 0, 'until one is refused after it was sent', $line($group, $a)->status_text());

	section('The user provider');
	$provider = RecipientGroupProviderRegistry::get('user');
	check($provider instanceof UserRecipientProvider, 'core registers the user provider');
	check($provider->resolve($ida) === array($ida), 'resolve() is the one id');
	check($provider->resolve(0) === array(), 'resolve(0) is nobody');
	check($provider->options() === array(), 'options() is empty: not in the campaign picker');
	check($provider->reference_label($ida) === $a->display_name(), 'reference_label() is the display name');

	section('MultiEmail recipient_group');
	$removed_only = eq_make_email('RemovedOnly');
	$removed_only->add_recipient_group('harness_fake', 1, 'remove');
	$matches = array();
	foreach (new MultiEmail(array('recipient_group' => array('provider' => 'harness_fake', 'reference_id' => 1))) as $e) {
		$matches[] = (int)$e->key;
	}
	check(in_array((int)$email->key, $matches, true), 'an email with the audience on its add side matches');
	check(!in_array((int)$removed_only->key, $matches, true), 'an email with the audience only on its remove side does not');
	check(!in_array((int)$empty->key, $matches, true), 'an email to a different audience does not');
	$count = count(new MultiEmail(array('recipient_group' => array('provider' => 'harness_fake', 'reference_id' => 1))));
	check($count === count($matches), 'count() agrees with iteration', "$count vs " . count($matches));
	$threw = false;
	try {
		count(new MultiEmail(array('recipient_group' => array('provider' => "x'; DROP", 'reference_id' => 1))));
	} catch (InvalidArgumentException $e) {
		$threw = true;
	}
	check($threw, 'a provider key that is not a key is refused');

} catch (\Throwable $e) {
	check(false, 'no exception', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
}

harness_finish();
