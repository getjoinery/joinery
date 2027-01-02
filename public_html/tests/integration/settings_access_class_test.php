<?php
/** @joinery-test
 * name: settings_access_class
 * tier: test-db
 * env: dev-only
 * needs: [test-db]
 * covers: [public_html/includes/SettingsWriter.php, public_html/includes/SettingsDeclarations.php, public_html/includes/SettingsFieldRenderer.php, public_html/settings.json, public_html/adm/logic/admin_settings_email_logic.php]
 */
/**
 * A setting that says where a stored credential, or the site's mail, is sent
 * changes at the level the credential does.
 *
 * A level 8 admin may open the Email page and may not read the mail password.
 * Pointing the site at a server of their own would hand it to them, and so
 * would having every mail redirected to them: a password reset of a level 10
 * account is a mail. Such a setting declares `"access_class": "keys"`, and
 * SettingsWriter holds it on every page that saves one.
 *
 * Run: php tests/run.php test-db --filter=settings_access_class
 *
 * @version 1.2 - the settings that reach every visitor's browser, or name where releases and help come from
 * @version 1.1 - the settings the sign-in protections hang on need a confirmation as well
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();
harness_test_mode();
require_once(__DIR__ . '/../lib/logic.php');

$snapshot = harness_settings_snapshot();
harness_defer(function () use ($snapshot) { harness_settings_restore($snapshot); });

$people = array();
$as = function (int $level) use (&$people): void {
	$people[$level] = $people[$level] ?? (int)make_user('SetClass' . $level, $level)->key;
	$_SESSION = array('usr_user_id' => $people[$level], 'loggedin' => true, 'permission' => $level);
};
$stored = function (string $name): ?string {
	$q = DbConnector::GetPreparedStatement('SELECT stg_value FROM stg_settings WHERE stg_name = ?');
	$q->execute(array($name));
	$value = $q->fetchColumn();
	return $value === false ? null : (string)$value;
};

// ---------------------------------------------------------------------------
section('Every setting that names where a credential goes says so');

// Fields that read like one and send nothing: what the plugin shows, or a
// public address no credential goes to.
$no_credential = array(
	'dns_filtering_dns_host' => 'the public name a device is told to use',
	'joinery_calls_turn_urls' => 'browsers call it, with a name and password made for one call',
);
$holders = array();
foreach (SettingsDeclarations::all() as $name => $d) {
	if (!empty($d['secret'])) $holders[$d['_source'] . '/' . $d['_group']] = $name;
}
$holders['joinery_ai/advanced'] = 'joinery_ai_fireworks_api_key';
$unmarked = array();
foreach (SettingsDeclarations::all() as $name => $d) {
	if (!empty($d['managed']) || !empty($d['secret']) || isset($no_credential[$name])) continue;
	if (!preg_match('/(internal_url|base_url|service_url|services_url|api_url|api_link|turn_urls|_host|_port|_endpoint)$/', $name)) continue;
	if (isset($holders[$d['_source'] . '/' . $d['_group']]) && ($d['access_class'] ?? '') !== 'keys') $unmarked[] = $name;
}
check($unmarked === array(), 'each address beside a credential is marked keys', implode(', ', $unmarked));

$marked = array();
foreach (SettingsDeclarations::active() as $name => $d) {
	if (isset($d['access_class']) && empty($d['managed'])) $marked[] = $name;
}
$mail = array('smtp_host', 'smtp_port', 'smtp_auth', 'mailgun_eu_api_link', 'email_service', 'email_fallback_service',
	'email_test_mode', 'email_test_recipient', 'connected_account_id', 'services_url');
check(array_diff($mail, $marked) === array(), 'so is what decides where the mail goes', implode(', ', array_diff($mail, $marked)));
$reach = array('tracking_code', 'enable_csp', 'csp_report_only', 'csp_strict_scripts', 'csp_form_hosts', 'upgrade_source', 'support_url');
check(array_diff($reach, $marked) === array(), 'so is what runs in every visitor\'s browser, and where releases and help come from', implode(', ', array_diff($reach, $marked)));
$backups = array();
foreach (SettingsDeclarations::forGroup('backups', 'core') as $d) $backups[] = $d['name'];
check($backups !== array() && array_diff($backups, $marked) === array(), 'and the backups group, whose own page is level 10', implode(', ', array_diff($backups, $marked)));
check(SettingsDeclarations::schemaErrors() === array(), 'the manifests are well-formed', implode('; ', SettingsDeclarations::schemaErrors()));

// ---------------------------------------------------------------------------
section('Below level 10 none of them changes');

$as(8);
$passed = array();
foreach ($marked as $name) {
	$before = $stored($name);
	$write = SettingsWriter::write(array($name => '17'), array('page' => 'settings_access_class_test'));
	if ($write['written'] !== array() || $stored($name) !== $before || strpos($write['errors'][$name][0] ?? '', 'level 10') === false) $passed[] = $name;
}
check(count($marked) >= 20 && $passed === array(), 'each is refused, naming the level, and nothing is stored', implode(', ', $passed));

$post = function (array $fields) {
	return harness_call_logic('adm/logic/admin_settings_email_logic.php', 'admin_settings_email_logic', $fields, 'POST');
};
$r = $post(array('email_test_mode' => '1', 'email_test_recipient' => 'mine@example.com'));
check(!empty($r->data['errors']) && $stored('email_test_recipient') !== 'mine@example.com', 'the Email page redirects no mail for a level 8', json_encode($r->data));

// The harness holds the mail service at smtp in memory; stored has to agree,
// or posting the stored one reads as choosing another, which is then checked.
Setting::put('email_service', 'smtp');
$same = array('smtp_host' => (string)$stored('smtp_host'), 'email_service' => (string)$stored('email_service'), 'defaultemailname' => 'Set Class');
$r = $post($same);
check(empty($r->data['errors']) && $stored('defaultemailname') === 'Set Class', 'their save of the rest of the page goes through, the locked values unchanged', json_encode($r->data));

$draw = function (string $name): string {
	$fw = new FormWriterV2HTML5('sac_form');
	ob_start();
	$out = SettingsFieldRenderer::renderGroup($fw, SettingsDeclarations::get($name)['_group'], array('only' => array($name)));
	return ob_get_clean() . (is_string($out) ? $out : '');
};
$html = $draw('smtp_host');
check(preg_match('/<input[^>]*name="smtp_host"[^>]*\sdisabled/', $html) === 1 && strpos($html, 'Only a level 10 admin may change this.') !== false,
	'the field is drawn locked, saying who may', $html);


// The Settings page sends every field of its boxes; what a browser sends of a
// locked one is nothing, and that must not read as switching it off.
$locked = array();
foreach ($reach as $name) {
	$html = $draw($name);
	if (strpos($html, 'Only a level 10 admin may change this.') === false) $locked[] = $name . ': not said';
	preg_match_all('/<(?:input|select|textarea)\b[^>]*\bname="' . $name . '"[^>]*>/', $html, $fields);
	foreach ($fields[0] as $field) {
		if (!preg_match('/\sdisabled\b/', $field)) $locked[] = $name . ': ' . $field;
	}
}
check($locked === array(), 'every field of these is drawn locked, so a browser sends none of them', implode(' | ', $locked));
$before = array_map($stored, $reach);
$r = harness_call_logic('adm/logic/admin_settings_logic.php', 'admin_settings_logic', array('site_description' => 'Set Class page'), 'POST');
check(empty($r->data['errors']) && array_map($stored, $reach) === $before, 'a level 8 saves the rest of the Settings page, and these stand as they were', json_encode($r->data['errors'] ?? null));

// ---------------------------------------------------------------------------
section('At level 10 they change');

$as(10);
$write = SettingsWriter::write(array('smtp_host' => 'sac.example.com', 'email_test_recipient' => 'sac@example.com'), array('page' => 'settings_access_class_test'));
check($write['errors'] === array() && $stored('smtp_host') === 'sac.example.com' && $stored('email_test_recipient') === 'sac@example.com', 'a level 10 saves them', json_encode($write));
check(strpos($draw('smtp_host'), ' disabled') === false, 'and is drawn an open field');

// ---------------------------------------------------------------------------
section('A setting the sign-in protections hang on is confirmed too');

$guards = array('passkeys_enabled', 'webDir', 'totp_require_admins', 'dns_recovery', 'passkey_android_apps');
$bare = array_filter($guards, function ($n) use ($marked) { return !SettingsDeclarations::needsStepUp($n) || !in_array($n, $marked, true); });
check($bare === array(), 'each is declared so, and needs level 10', implode(', ', $bare));
if (session_id() === '') @session_start();
Access::$check_cli_persons = true;
$as(10);
$boss = new User($people[10], TRUE);
$boss->enable_totp('JBSWY3DPEHPK3PXP');
$was = (string)$stored('passkeys_enabled');
$name_was = (string)$stored('site_name');
$site_name = 'Set Class ' . bin2hex(random_bytes(3));
// These are written to the test database, so they are put back in it.
harness_defer(function () use ($was, $name_was) {
	Setting::put('passkeys_enabled', $was);
	Setting::put('site_name', $name_was);
});
$to = $was === '1' ? '0' : '1';
$write = SettingsWriter::write(array('passkeys_enabled' => $to, 'site_name' => $site_name), array('page' => 'settings_access_class_test'));
check(!empty($write['step_up_required']) && $stored('passkeys_enabled') === $was && $stored('site_name') !== $site_name,
	'unconfirmed, nothing on the page is saved', json_encode($write));
check(SettingsWriter::typed('site_name') === $site_name, 'and what was typed is kept');
$write = SettingsWriter::write(array('passkeys_enabled' => $was, 'site_name' => $site_name), array('page' => 'settings_access_class_test'));
check($write['errors'] === array() && $stored('site_name') === $site_name, 'a page that posts it unchanged is not asked', json_encode($write));
SessionControl::get_instance()->stamp_second_factor();
$write = SettingsWriter::write(array('passkeys_enabled' => $to), array('page' => 'settings_access_class_test'));
check($write['errors'] === array() && $stored('passkeys_enabled') === $to, 'confirmed, it changes', json_encode($write));

$_SESSION = array();
$write = SettingsWriter::write(array('smtp_host' => 'sac2.example.com'), array('page' => 'settings_access_class_test'));
check($write['errors'] === array() && $stored('smtp_host') === 'sac2.example.com', 'a command-line run is the server\'s own');

harness_finish();
