<?php
/** @joinery-test
 * name: settings_refused_save
 * tier: db
 * env: dev-only
 * needs: []
 * covers: [public_html/includes/SettingsWriter.php, public_html/includes/SettingsFieldRenderer.php, public_html/adm/admin_settings.php, public_html/adm/admin_settings_email.php, public_html/adm/admin_settings_plugins.php, public_html/adm/logic/admin_settings_logic.php, public_html/adm/logic/admin_settings_email_logic.php, public_html/adm/logic/admin_settings_plugins_logic.php, public_html/plugins/store/admin/logic/admin_settings_payments_logic.php, public_html/plugins/mailbox/logic/admin_mailbox_settings_logic.php, public_html/adm/admin_backups.php, public_html/adm/logic/admin_backups_logic.php]
 */
/**
 * A settings save that is refused: nothing is stored, and the page that says
 * why still holds everything that was typed, except a password or a key.
 *
 * Each page is sent a form with one value its rule refuses, inside a database
 * transaction that is always rolled back: were the save accepted after all, the
 * settings of the box this runs on would still be as they were.
 *
 * Run: php tests/integration/settings_refused_save_test.php
 *
 * @version 1.1 - a stored value that is no number is said under its box (B544)
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/logic.php');
require_once(__DIR__ . '/../lib/page.php');
harness_boot();
if (session_status() === PHP_SESSION_NONE) @session_start();

$admin = make_user('RefusedSave' . bin2hex(random_bytes(3)), 10);
$typed = 'typed' . bin2hex(random_bytes(4));

/** The page as it answers this form: [field name => value drawn], and the HTML. */
$send = function (string $file, string $url, array $post, array $settings = array()) use ($admin): array {
	$code = 'DbConnector::get_instance()->get_db_link()->beginTransaction();'
		. ' require(PathHelper::getIncludePath(' . var_export($file, true) . '));';
	list($html, $status, $errors) = harness_page_in_child('', array('code' => $code, 'uri' => $url, 'post' => $post, 'user' => (int)$admin->key, 'level' => 10, 'settings' => $settings));
	$doc = new DOMDocument();
	@$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
	$xpath = new DOMXPath($doc);
	$drawn = array();
	foreach ($xpath->query('//input[@name]') as $input) {
		$type = $input->getAttribute('type');
		if ($type === 'checkbox') { $drawn[$input->getAttribute('name')] = $input->hasAttribute('checked') ? '1' : '0'; }
		elseif ($type !== 'radio' || $input->hasAttribute('checked')) { $drawn[$input->getAttribute('name')] = $input->getAttribute('value'); }
	}
	foreach ($xpath->query('//select[@name]') as $select) {
		$chosen = $xpath->query('.//option[@selected]', $select)->item(0);
		$drawn[$select->getAttribute('name')] = $chosen ? $chosen->getAttribute('value') : null;
	}
	foreach ($xpath->query('//textarea[@name]') as $area) { $drawn[$area->getAttribute('name')] = $area->textContent; }
	// DbConnector takes back a transaction left open when the process ends, and says so.
	check(strpos($errors, 'TRANSACTION_LEFT_OPEN') !== false, 'the form was sent inside a transaction that is taken back', substr($errors, 0, 300));
	return array($drawn, $html, $status . ' ' . substr($errors, 0, 300));
};
/** Is every value of $post on the page as it was sent? */
$kept = function (array $post, array $drawn): array {
	$lost = array();
	foreach ($post as $name => $value) { if (($drawn[$name] ?? null) !== $value) { $lost[$name] = $drawn[$name] ?? 'not drawn'; } }
	return $lost;
};
$stored = function (array $names): array {
	$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT stg_name, md5(stg_value) FROM stg_settings WHERE stg_name = ANY(?) ORDER BY stg_name');
	$q->execute(array('{' . implode(',', $names) . '}'));
	return $q->fetchAll(PDO::FETCH_KEY_PAIR);
};
$settings = Globalvars::get_instance();
$other = function (string $name) use ($settings): string { return (string)$settings->get_setting($name) === '1' ? '0' : '1'; };

$pages = array(
	'Settings' => array('adm/admin_settings.php', '/admin/admin_settings',
		array('privacy_url' => 'javascript:' . $typed, 'site_name' => 'Name ' . $typed, 'site_description' => 'About ' . $typed, 'register_active' => $other('register_active')), array(), array()),
	'Email' => array('adm/admin_settings_email.php', '/admin/admin_settings_email',
		array('smtp_port' => '99999', 'smtp_host' => $typed . '.example.test', 'defaultemailname' => 'From ' . $typed, 'email_service' => 'smtp'), array('smtp_password' => 'Secret-' . $typed), array('email_service' => 'mailgun', 'email_fallback_service' => '')),
	'Payments' => array('plugins/store/admin/admin_settings_payments.php', '/plugins/store/admin/admin_settings_payments',
		array('stripe_api_key' => 'pk_' . $typed, 'use_paypal_checkout' => $other('use_paypal_checkout')), array('stripe_api_pkey' => 'Secret-' . $typed), array()),
	'Plugins' => array('adm/admin_settings_plugins.php', '/admin/admin_settings_plugins?plugin=store',
		array('max_subscriptions_per_user' => '0', 'subscriptions_active' => $other('subscriptions_active')), array('stripe_api_pkey' => 'Secret-' . $typed), array()),
	'Mailbox' => array('plugins/mailbox/admin/admin_mailbox_settings.php', '/plugins/mailbox/admin/admin_mailbox_settings',
		array('mailbox_log_retention_days' => '-1', 'mailbox_forwarding_max_destinations' => '4321'), array(), array()),
	'Backups' => array('adm/admin_backups.php', '/admin/admin_backups',
		array('backup_retention_days' => '-1', 'backup_path_slug' => $typed), array(), array()),
);
$extra = array('Plugins' => array('plugin_settings_target' => 'store'), 'Mailbox' => array('save_settings' => '1'), 'Backups' => array('action' => 'save_schedule'));
foreach ($pages as $title => list($file, $url, $post, $secret, $as_if)) {
	section($title);
	$names = array_keys($post + $secret);
	$before = $stored($names);
	list($drawn, $html, $child) = $send($file, $url, $post + $secret + ($extra[$title] ?? array()), $as_if);
	check($kept($post, $drawn) === array(), 'every value is drawn as it was typed', json_encode($kept($post, $drawn)) . ' ' . $child);
	check($stored($names) === $before, 'and none of them is stored');
	if ($secret) {
		check(strpos($html, reset($secret)) === false, 'a key that was typed is not on the page');
	}
}

section('A box unticked on a form that is refused');
$bools = array('mailbox_spam_filtering_enabled', 'mailbox_from_show_via');
$on = array_fill_keys($bools, '1');
list($drawn) = $send('plugins/mailbox/admin/admin_mailbox_settings.php', '/plugins/mailbox/admin/admin_mailbox_settings', array('save_settings' => '1', 'mailbox_log_retention_days' => '-1'), $on);
check($kept(array_fill_keys($bools, '0'), $drawn) === array(), 'stays unticked', json_encode($kept(array_fill_keys($bools, '0'), $drawn)));

section('What is kept, and for how long');
$_SESSION['usr_user_id'] = (int)$admin->key;
$_SESSION['permission'] = 10;
$_SESSION['loggedin'] = 1;
$link = DbConnector::get_instance()->get_db_link();
$link->beginTransaction();
$write = SettingsWriter::write(array('smtp_port' => '99999', 'smtp_password' => 'Secret-' . $typed, 'no_such_setting_' . $typed => 'x'), array('page' => 'settings_refused_save_test', 'source' => 'core'));
check(isset($write['errors']['smtp_port']) && SettingsWriter::typed('smtp_port') === '99999', 'a refused value is', json_encode($write['errors']));
check(SettingsWriter::typed('smtp_password') === null && SettingsWriter::typed('no_such_setting_' . $typed) === null, 'a password and a name that is no setting are not');
SettingsWriter::write(array(), array('page' => 'settings_refused_save_test'));
check(SettingsWriter::typed('smtp_port') === null, 'the next save starts with nothing kept');

section('A stored value that is no number (B544)');
$draw = function (string $value): string {
	ob_start();
	SettingsFieldRenderer::renderGroup(new FormWriterV2HTML5('b544'), 'api', array('only' => array('api_session_key_lifetime_days'), 'values' => array('api_session_key_lifetime_days' => $value)));
	return html_entity_decode((string)ob_get_clean(), ENT_QUOTES);
};
check(strpos($draw('3 months'), 'Stored as "3 months". Enter a whole number, in digits only.') !== false, 'is said under its box, which the browser draws empty', $draw('3 months'));
check(strpos($draw('90'), 'Stored as') === false && strpos($draw(''), 'Stored as') === false, 'a number, or a blank, has nothing under it');
SettingsWriter::write(array('api_session_key_lifetime_days' => 'x days'), array('page' => 'settings_refused_save_test', 'source' => 'core'));
check(SettingsWriter::typed('api_session_key_lifetime_days') === 'x days' && strpos($draw('3 months'), 'Stored as') === false,
	'nor has a box that shows what was typed and refused: that is not what is stored');
SettingsWriter::write(array(), array('page' => 'settings_refused_save_test'));

section('An accepted save on the Mailbox page');
list($drawn) = $send('plugins/mailbox/admin/admin_mailbox_settings.php', '/plugins/mailbox/admin/admin_mailbox_settings', array('save_settings' => '1', 'mailbox_log_retention_days' => '-1'));
$numbers = array();
foreach (array_keys($drawn) as $i => $name) {
	if ((SettingsDeclarations::get($name)['type'] ?? '') === 'number') { $numbers[$name] = (string)(700 + $i); }
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $numbers + array('save_settings' => '1');
$result = harness_call_logic('plugins/mailbox/logic/admin_mailbox_settings_logic.php', 'admin_mailbox_settings_logic', $_POST);
$lost = array_diff_assoc(array_map('md5', $numbers), $stored(array_keys($numbers)));
check(count($numbers) >= 11 && !empty($result->redirect) && $lost === array(), 'stores every number the page draws', count($numbers) . ' drawn; not stored: ' . implode(', ', array_keys($lost)));
$_POST = array();
$_SERVER['REQUEST_METHOD'] = 'GET';

section('An accepted save on the Email page');
$result = harness_call_logic('adm/logic/admin_settings_email_logic.php', 'admin_settings_email_logic', array());
$link->rollBack();
check($result->redirect === '/admin/admin_settings_email', 'comes back to the Email page', (string)$result->redirect);

unset($_SESSION['usr_user_id'], $_SESSION['permission'], $_SESSION['loggedin'], $_SESSION['saved_messages']);
harness_finish();
