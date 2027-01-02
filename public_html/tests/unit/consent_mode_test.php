<?php
/** @joinery-test
 * name: consent_mode
 * tier: safe
 * env: any
 * needs: []
 * covers: [public_html/includes/ConsentHelper.php, public_html/settings.json]
 */
/**
 * PURPOSE: which cookie banner a site shows is its setting and nothing else.
 * Pinned:
 *   - the setting offers off, the strict banner and the opt-out, the strict
 *     banner by default, and no choice that claims to look a visitor up;
 *   - a stored value the code does not know, 'auto' among them, is the strict
 *     banner, and nothing about the visitor's session changes that;
 *   - a page inside a phone app shows no banner and carries no tracking code in
 *     any mode, and where the site asks for consent none is taken as given.
 *
 * Run: php tests/unit/consent_mode_test.php
 *
 * @version 1.1 - pages inside a phone app
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

section('What the setting offers');
$declared = null;
foreach (json_decode((string)file_get_contents(PathHelper::getIncludePath('settings.json')), true)['settings'] as $row) {
	if (($row['name'] ?? '') === 'cookie_consent_mode') {
		$declared = $row;
	}
}
check($declared !== null, 'the cookie consent mode is a declared setting');
check(array_keys((array)($declared['options'] ?? array())) === array('off', 'gdpr', 'ccpa'),
	'it offers off, the strict banner and the opt-out', json_encode(array_keys((array)($declared['options'] ?? array()))));
check(($declared['default'] ?? null) === 'gdpr', 'the strict banner is the default', json_encode($declared['default'] ?? null));

section('What each stored value shows');
$consent = ConsentHelper::get_instance();
$session_before = $_SESSION ?? array();
harness_defer(function () use ($session_before) { $_SESSION = $session_before; });
// A visitor's session that says what they were shown before decides nothing.
$_SESSION['consent_mode'] = 'off';
foreach (array('off' => 'off', 'gdpr' => 'gdpr', 'ccpa' => 'ccpa', 'auto' => 'gdpr', 'something-else' => 'gdpr') as $stored => $shown) {
	harness_set_setting_mem('cookie_consent_mode', $stored);
	check($consent->getMode() === $shown, "stored '$stored' is '$shown'", $consent->getMode());
	check($consent->isEnabled() === ($shown !== 'off'), "  and the banner is " . ($shown === 'off' ? 'off' : 'on'));
}
harness_set_setting_mem('cookie_consent_mode', 'auto');
check(strpos($consent->renderConsentBanner(), '"mode":"gdpr"') !== false, "a site still storing 'auto' prints the strict banner");
check($consent->allowsAnalytics() === false, 'and records no visit before the visitor says yes');

section('Inside a phone app');
$page = new PublicPage();
foreach (array('gdpr', 'ccpa', 'off') as $mode) {
	harness_set_setting_mem('cookie_consent_mode', $mode);
	harness_set_setting_mem('tracking_code', '<script src="https://stats.example.test/t.js"></script>'); // jy-allow-script: a sample of what an operator stores
	unset($_SESSION['app_context']);
	check(($consent->renderConsentBanner() !== '') === ($mode !== 'off'), "$mode: a browser's page " . ($mode === 'off' ? 'has no banner' : 'has the banner'));
	check(strpos($page->renderTrackingCode(), 'stats.example.test') !== false, "$mode: and carries the site's tracking code");
	$_SESSION['app_context'] = array('api_key_id' => 1, 'client_app' => 'joinery-member-ios', 'checked_time' => time());
	check($consent->renderConsentBanner() === '', "$mode: the app's page has no banner");
	check($page->renderTrackingCode() === '', "$mode: nor the tracking code");
	check($consent->allowsAnalytics() === ($mode === 'off'), "$mode: " . ($mode === 'off' ? 'no consent is needed, as everywhere' : 'no consent is taken as given'));
}

harness_finish();
