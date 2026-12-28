<?php
/** @joinery-test
 * name: model_rules_on_every_save
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * A model's own rules run on every save (spec model_rules_on_every_save),
 * whether or not the caller ran prepare():
 *
 *  - a save that breaks a rule, with no prepare() call, is refused with the
 *    rule's own words and writes nothing, on a new row and on a stored one
 *  - a 'stamp_on_save' column is set on insert and on update
 *  - a name stored as it is survives an unrelated save; a name being changed
 *    is still tidied
 *  - a time zone name nobody knows is refused where it is written, and one
 *    stored before the rule stops no other save
 *  - a name rule holds among live rows: one in the trash is saved, and is not
 *    restored beside a newer row of its name
 *  - a boards rule refuses (it used to return a result nobody read)
 *
 * @version 1.5 - a time zone nobody knows
 * @version 1.4 - the same for backup targets, hosts, mailboxes, agent files, products and posts
 * @version 1.3 - names among live rows and rows in the trash
 * @version 1.2 - a broken rule refuses the save
 * @version 1.1 - reads the mode a command-line run asks for (JOINERY_MODEL_RULES);
 *                the trash case breaks its rule in the table, so it runs in either mode
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('A broken rule refuses the save, without prepare()');
$db = DbConnector::get_instance()->get_db_link();
$refusal = function (SystemBase $row): string {
	try { $row->save(); } catch (Throwable $e) { return $e->getMessage(); }
	return '';
};
$code_name = 'MRTEST' . strtoupper(bin2hex(random_bytes(4)));
$code = new CouponCode(NULL);
$code->set('ccd_code', $code_name);
$code->set('ccd_amount_discount', 5);
$code->set('ccd_percent_discount', 10);   // CouponCode::prepare(): an amount or a percent, not both
$said = $refusal($code);
if ($code->key) {
	harness_register_row('ccd_coupon_codes', 'ccd_coupon_code_id', (int)$code->key);
}
check(strpos($said, 'Coupon cannot have an amount and a percent') !== false, 'a new row is refused in the rule\'s own words', $said);
check(!$code->key && CouponCode::GetByColumn('ccd_code', $code_name, true) === NULL, 'and nothing is written');
$code->set('ccd_percent_discount', NULL);
check($refusal($code) === '' && $code->key, 'the same row put right is saved');
harness_register_row('ccd_coupon_codes', 'ccd_coupon_code_id', (int)$code->key);
$code = new CouponCode((int)$code->key, true);
$code->set('ccd_percent_discount', 10);
$said = $refusal($code);
$stored = new CouponCode((int)$code->key, true);
check($said !== '' && !$stored->get('ccd_percent_discount'), 'a stored row is refused the same, and keeps what it held', $said);

section('A name is unique among live rows');
$mail_name = 'mrtest-' . strtolower(bin2hex(random_bytes(4))) . '.example';
$mail_domain = function () use ($mail_name): InboundEmailDomain {
	$d = new InboundEmailDomain(NULL);
	$d->set('ied_domain', $mail_name);
	$d->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$d->key);
	return new InboundEmailDomain((int)$d->key, true);
};
if (PluginHelper::isPluginActive('mailbox')) {
	$old = $mail_domain();
	$old->soft_delete();
	$new = $mail_domain();
	$old = new InboundEmailDomain((int)$old->key, true);
	check($refusal($old) === '', 'one in the trash is saved while a newer one holds the name', $refusal($old));
	$said = '';
	$shown = false;
	try { $old->undelete(); } catch (Throwable $e) { $said = $e->getMessage(); $shown = $e instanceof DisplayableErrorMessage; }
	check($said === 'Domain already exists.' && $shown, 'it is not restored beside it, and the person is told why', $said);
	check((string)(new InboundEmailDomain((int)$old->key, true))->get('ied_delete_time') !== '', 'and stays in the trash');
	check($refusal($new) === '', 'the live one is saved', $refusal($new));
} else {
	harness_skip('a mail domain in the trash', 'the mailbox plugin is not active here');
}

// The other models that name a thing: [table, key column, the refusal's first words, a new row of the name].
$named = array();
$tag = strtolower(bin2hex(random_bytes(4)));
$named['BackupTarget'] = array('bkt_backup_targets', 'bkt_backup_target_id', 'Another backup target is already called', function () use ($tag) {
	$t = new BackupTarget(NULL);
	foreach (array('bkt_name' => harness_fixture_name('MR target ' . $tag), 'bkt_provider' => 'generic', 'bkt_bucket' => 'mrtest', 'bkt_enabled' => false,
		'bkt_credentials' => array('access_key' => 'TESTKEY', 'secret_key' => 'TESTSECRET', 'region' => 'x', 'endpoint' => 'http://127.0.0.1:9')) as $k => $v) {
		$t->set($k, $v);
	}
	return $t;
});
if (PluginHelper::isPluginActive('server_manager')) {
	$named['ManagedHost'] = array('mgh_managed_hosts', 'mgh_managed_host_id', 'A host with this slug already exists.', function () use ($tag) {
		$h = new ManagedHost(NULL);
		foreach (array('mgh_slug' => 'mrtest-' . $tag, 'mgh_name' => harness_fixture_name('MR host ' . $tag), 'mgh_host' => '192.0.2.63') as $k => $v) {
			$h->set($k, $v);
		}
		return $h;
	});
}
if (PluginHelper::isPluginActive('mailbox')) {
	$named['InboundEmailAlias'] = array('iea_inbound_email_aliases', 'iea_inbound_email_alias_id', 'This alias already exists for this domain.', function () use ($new) {
		$a = new InboundEmailAlias(NULL);
		foreach (array('iea_ied_inbound_email_domain_id' => (int)$new->key, 'iea_alias' => 'mrtest', 'iea_delivery_mode' => InboundEmailAlias::MODE_STORE) as $k => $v) {
			$a->set($k, $v);
		}
		return $a;
	});
}
if (PluginHelper::isPluginActive('store')) {
	$named['Product'] = array('pro_products', 'pro_product_id', 'This product link already exists.', function () use ($tag) {
		$p = new Product(NULL);
		$p->set('pro_name', harness_fixture_name('MR product ' . $tag));
		$p->set('pro_link', 'mrtest-product-' . $tag);
		return $p;
	});
}
if (PluginHelper::isPluginActive('joinery_blog')) {
	$post_author = User::CreateNew(array(
		'usr_email' => 'mrtest-' . bin2hex(random_bytes(4)) . '@example.com',
		'password' => bin2hex(random_bytes(12)),
		'usr_first_name' => 'Post',
		'usr_last_name' => 'Author',
	), true);
	harness_register_row('usr_users', 'usr_user_id', (int)$post_author->key);
	$named['Post'] = array('pst_posts', 'pst_post_id', 'This page link is a duplicate.', function () use ($tag, $post_author) {
		$p = new Post(NULL);
		$p->set('pst_usr_user_id', (int)$post_author->key);
		$p->set('pst_title', harness_fixture_name('MR post ' . $tag));
		$p->set('pst_link', 'mrtest-post-' . $tag);
		return $p;
	});
}
foreach ($named as $class => $n) {
	list($table, $pkey, $words, $make) = $n;
	$row = function () use ($class, $table, $pkey, $make) {
		$o = $make();
		$o->save();
		harness_register_row($table, $pkey, (int)$o->key);
		return new $class((int)$o->key, true);
	};
	$old_row = $row();
	$old_row->soft_delete();
	$row();
	$old_row = new $class((int)$old_row->key, true);
	check($refusal($old_row) === '', "$class: one in the trash is saved while a newer one holds the name", $refusal($old_row));
	$said = '';
	$shown = false;
	try { $old_row->undelete(); } catch (Throwable $e) { $said = $e->getMessage(); $shown = $e instanceof DisplayableErrorMessage; }
	check(strpos($said, $words) === 0 && (string)(new $class((int)$old_row->key, true))->get($class::$prefix . '_delete_time') !== '',
		"$class: and is not restored beside it", $said);
	if ($class === 'InboundEmailAlias') {
		// The Mailboxes page restores one with nothing to catch the refusal, so the person reads these words.
		check($shown, 'InboundEmailAlias: and the person is told why');
	}
}

// An agent file names the files it is written to. Asked in memory: no agent file is stored by this test.
$live_file = (new MultiAgentFile(array('deleted' => false)))->first();
$live_targets = $live_file ? $live_file->get_target_filenames_array() : array();
if ($live_targets) {
	$asked = function (bool $in_trash) use ($live_targets): string {
		$f = new AgentFile(NULL);
		$f->set('agf_name', 'model rules test, never saved');
		$f->set('agf_target_filenames', $live_targets);
		if ($in_trash) { $f->set('agf_delete_time', '2001-01-01 00:00:00'); }
		try { $f->prepare(); } catch (Throwable $e) { return $e->getMessage(); }
		return '';
	};
	check($asked(true) === '', 'AgentFile: one in the trash keeps a file name a live one took', $asked(true));
	check(strpos($asked(false), 'already used by agent file') !== false, 'AgentFile: a live one is refused it', $asked(false));
} else {
	harness_skip('an agent file in the trash', 'no live agent file names a file here');
}

section('What a check finds is stored on a row older than a rule');
// Rows as they stood before the rule, written past the model.
if (PluginHelper::isPluginActive('server_manager')) {
	$n = new ManagedNode(NULL);
	foreach (array('mgn_name' => harness_fixture_name('MR node ' . $tag), 'mgn_slug' => 'mrtest-node-' . $tag, 'mgn_host' => '192.0.2.64') as $k => $v) { $n->set($k, $v); }
	$n->save();
	harness_register_row('mgn_managed_nodes', 'mgn_managed_node_id', (int)$n->key);
	$db->prepare('UPDATE mgn_managed_nodes SET mgn_host = ?, mgn_ssh_user = ? WHERE mgn_managed_node_id = ?')->execute(array('-bad host', 'a b', (int)$n->key));
	$n = new ManagedNode((int)$n->key, true);
	$said = '';
	try { $n->set('mgn_uptime_last_error', 'did not answer'); $n->save(); } catch (Throwable $e) { $said = $e->getMessage(); }
	check($said === '' && (new ManagedNode((int)$n->key, true))->get('mgn_uptime_last_error') === 'did not answer',
		'a server whose stored address breaks the rule is still reported down', $said);
	$said = '';
	try { $n->set('mgn_host', '-oProxyCommand=x'); $n->save(); } catch (Throwable $e) { $said = $e->getMessage(); }
	check($said === 'SSH host must be a hostname or an IP address.', 'and a bad address written to it is refused', $said);
}
if (PluginHelper::isPluginActive('mailbox')) {
	$d = new InboundEmailDomain(NULL);
	$d->set('ied_domain', 'mrold-' . $tag . '.example');
	$d->save();
	harness_register_row('ied_inbound_email_domains', 'ied_inbound_email_domain_id', (int)$d->key);
	$db->prepare('UPDATE ied_inbound_email_domains SET ied_domain = ? WHERE ied_inbound_email_domain_id = ?')->execute(array('mrold_' . $tag, (int)$d->key));
	$d = new InboundEmailDomain((int)$d->key, true);
	$said = '';
	try { $d->set('ied_setup_status', 'attention'); $d->save(); } catch (Throwable $e) { $said = $e->getMessage(); }
	check($said === '', 'so is a mail domain whose stored name breaks the rule', $said);
	$said = '';
	try { $d->set('ied_domain', 'not a domain'); $d->save(); } catch (Throwable $e) { $said = $e->getMessage(); }
	check($said === 'Invalid domain format.', 'and a bad name written to it is refused', $said);
}

section('stamp_on_save');
$job = new ManagementJob(NULL);
$job->set('mjb_job_type', 'model_rules_test');
$job->set('mjb_commands', array());
$job->save();
harness_register_row('mjb_management_jobs', 'mjb_management_job_id', (int)$job->key);
$first = (string)$job->get('mjb_update_time');
check($first !== '', 'set on insert', $first);
$db->prepare('UPDATE mjb_management_jobs SET mjb_update_time = ? WHERE mjb_management_job_id = ?')
	->execute(array('2001-01-01 00:00:00', (int)$job->key));
$job = new ManagementJob((int)$job->key, true);
$job->set('mjb_status', 'pending');
$job->save();
$again = (string)(new ManagementJob((int)$job->key, true))->get('mjb_update_time');
check(strpos($again, '2001-01-01') !== 0, 'and moved on an update', $again);
$db->prepare('UPDATE mjb_management_jobs SET mjb_update_time = ? WHERE mjb_management_job_id = ?')
	->execute(array('2001-01-01 00:00:00', (int)$job->key));
$job = new ManagementJob((int)$job->key, true);
$job->save();
$idle = (string)(new ManagementJob((int)$job->key, true))->get('mjb_update_time');
check(strpos($idle, '2001-01-01') === 0, 'and left alone by a save with nothing to write', $idle);

section('Names are tidied as they are typed, never on an unrelated save');
$user = User::CreateNew(array(
	'usr_email' => 'mrtest-' . bin2hex(random_bytes(4)) . '@example.com',
	'password' => bin2hex(random_bytes(12)),
	'usr_first_name' => 'Ada',
	'usr_last_name' => 'Lovelace',
), true);
harness_register_row('usr_users', 'usr_user_id', (int)$user->key);
$db->prepare('UPDATE usr_users SET usr_last_name = ? WHERE usr_user_id = ?')->execute(array('van der berg', (int)$user->key));
$user = new User((int)$user->key, true);
$user->set('usr_timezone', 'UTC');
$user->save();
check((new User((int)$user->key, true))->get('usr_last_name') === 'van der berg', 'a stored name survives an unrelated save as it is');
$user->set('usr_last_name', 'MCDONALD');
$user->save();
check((new User((int)$user->key, true))->get('usr_last_name') === 'Mcdonald', 'a name being changed is tidied', (new User((int)$user->key, true))->get('usr_last_name'));

section('A time zone nobody knows is refused by every save that writes one');
$user = new User((int)$user->key, true);
$said = '';
try { $user->set('usr_timezone', 'Mars/Olympus'); $user->save(); } catch (Throwable $e) { $said = $e->getMessage(); }
check($said === 'The timezone you entered is invalid.' && (new User((int)$user->key, true))->get('usr_timezone') === 'UTC',
	'with the words the pages use, and nothing is written', $said);
$user = new User((int)$user->key, true);
$said = '';
try { $user->set('usr_timezone', 'Asia/Calcutta'); $user->save(); } catch (Throwable $e) { $said = $e->getMessage(); }
check($said === '' && (new User((int)$user->key, true))->get('usr_timezone') === 'Asia/Calcutta', 'an old name still in use is taken', $said);
$db->prepare('UPDATE usr_users SET usr_timezone = ? WHERE usr_user_id = ?')->execute(array('Mars/Olympus', (int)$user->key));
$user = new User((int)$user->key, true);
$said = '';
try { $user->set('usr_nickname', 'Ada'); $user->save(); } catch (Throwable $e) { $said = $e->getMessage(); }
check($said === '' && (new User((int)$user->key, true))->get('usr_nickname') === 'Ada', 'a bad name stored before the rule stops no other save', $said);
$user->set('usr_timezone', 'UTC');
$user->save();

section('A row going to the trash is not judged by the rules');
$bad = new CouponCode(NULL);
$bad->set('ccd_code', 'MRDEL' . strtoupper(bin2hex(random_bytes(4))));
$bad->set('ccd_amount_discount', 5);
$bad->save();
harness_register_row('ccd_coupon_codes', 'ccd_coupon_code_id', (int)$bad->key);
// An old row that breaks a rule written since: the table holds both discounts.
$db->prepare('UPDATE ccd_coupon_codes SET ccd_percent_discount = 10 WHERE ccd_coupon_code_id = ?')->execute(array((int)$bad->key));
$bad = new CouponCode((int)$bad->key, true);
if (isset(CouponCode::$field_specifications['ccd_delete_time'])) {
	$thrown = '';
	try { $bad->soft_delete(); } catch (Throwable $e) { $thrown = $e->getMessage(); }
	check($thrown === '', 'soft_delete() runs no model rule on a row that breaks one', $thrown);
} else {
	check(true, 'coupon codes have no soft delete here (skipped)');
}

section('A boards rule refuses');
if (class_exists('BoardCard')) {
	$card = new BoardCard(NULL);
	$card->set('bcd_title', '   ');
	$refused = false;
	try { $card->prepare(); } catch (DisplayableUserException $e) { $refused = strpos($e->getMessage(), 'A card needs a title') !== false; }
	check($refused, 'a card with a blank title is refused');
} else {
	check(true, 'boards is not active here (skipped)');
}

harness_finish();
