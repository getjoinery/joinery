<?php
/** @joinery-test
 * name: dns_publish_banner
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */

/**
 * The verdict the operator reads after pressing publish.
 *
 * A publish that reached nothing — a refused credential, a zone the token
 * cannot see — once flashed in success green, which reads as published and
 * sends someone away believing their DNS is live. The severity is therefore
 * part of the contract, not styling: green only when every planned record is
 * in place, amber when some landed and some did not, red when none did.
 *
 * Runs offline in well under a second — no network, no DB.
 *
 * Run:  php tests/dns/dns_publish_banner_test.php
 *
 * @version 1.1 - a skipped record is amber, matching this file's own contract:
 *                green only when every planned record is in place
 */

require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('includes/dns/DnsPublishBox.php'));
require_once(PathHelper::getIncludePath('includes/dns/DnsRecord.php'));

/** One entry of the per-record result list DnsReconciler::apply() returns. */
function result_row(string $action, bool $ok, string $reason = ''): array {
	return array(
		'record' => new DnsRecord('TXT', 'example.com', 'v=spf1 -all'),
		'action' => $action,
		'ok'     => $ok,
		'reason' => $reason,
	);
}

function publish_result(array $results, string $error = ''): array {
	return array('results' => $results, 'error' => $error, 'accounts' => array());
}

section('Nothing reached the provider');

$refused = publish_result(array(), 'Cloudflare refused the token (403): the token is restricted by client IP.');
check(DnsPublishBox::resultSeverity($refused) === DisplayMessage::MESSAGE_ERROR,
	'a credential the provider refused is an error, never an announcement');
check(DnsPublishBox::summarizeResults($refused) === $refused['error'],
	'and the banner carries the provider reason verbatim');

$no_zone = publish_result(array(), 'This credential can see no zone covering example.com.');
check(DnsPublishBox::resultSeverity($no_zone) === DisplayMessage::MESSAGE_ERROR,
	'a zone the credential cannot see is an error');

section('Some records landed and some did not');

$partial = publish_result(array(
	result_row('created', true),
	result_row('failed', false, 'the provider rejected the value'),
));
check(DnsPublishBox::resultSeverity($partial) === DisplayMessage::MESSAGE_WARNING,
	'a partial publish warns rather than claiming success');

$all_failed = publish_result(array(
	result_row('failed', false, 'the provider rejected the value'),
	result_row('failed', false, 'the provider rejected the value'),
));
check(DnsPublishBox::resultSeverity($all_failed) === DisplayMessage::MESSAGE_ERROR,
	'every record failing is an error, not a warning');

section('The whole plan is in place');

check(DnsPublishBox::resultSeverity(publish_result(array(
	result_row('created', true), result_row('updated', true), result_row('adopted', true),
))) === DisplayMessage::MESSAGE_ANNOUNCEMENT, 'writes that all succeeded announce success');

check(DnsPublishBox::resultSeverity(publish_result(array(
	result_row('unchanged', true), result_row('unchanged', true),
))) === DisplayMessage::MESSAGE_ANNOUNCEMENT, 'a domain that already matched is success with nothing written');

// A SKIP IS NOT A SUCCESS, and this check used to say the opposite — against
// this file's own stated contract, two dozen lines above: green only when every
// planned record is in place.
//
// The reasoning it carried was that a skip is a choice the operator made in the
// diff. In practice it is usually the choice they did not know they were making:
// the adopt and cutover confirmations are unticked by default, so pressing Apply
// without noticing them skips every record needing one. Reported green, that is
// an operator who believes their DNS is live and whose records were never
// written — the exact failure this file exists to prevent.
check(DnsPublishBox::resultSeverity(publish_result(array(
	result_row('created', true), result_row('skipped', true),
))) === DisplayMessage::MESSAGE_WARNING, 'a skipped record turns the banner amber — it was asked for and is not published');

check(DnsPublishBox::resultSeverity(publish_result(array(
	result_row('skipped', true), result_row('skipped', true),
))) === DisplayMessage::MESSAGE_WARNING, 'a publish that skipped everything is never green');

section('Where the box sends the operator back to');

check(DnsPublishBox::urlWith('/admin/page#relay-section', array('dns_show' => '1', 'dns_provider' => 'cloudflare'))
	=== '/admin/page?dns_show=1&dns_provider=cloudflare#relay-section',
	'a page returning to its own section keeps the query before the fragment, where the server sees it');
check(DnsPublishBox::urlWith('/admin/page?id=4', array('dns_show' => '1')) === '/admin/page?id=4&dns_show=1',
	'a query already there is added to');

section('Choosing another provider stays on the page it was chosen on');

check(DnsPublishBox::getFormParts('/profile/sites?dns_site=7&tab=dns#records') === array('/profile/sites#records', array('dns_site' => '7', 'tab' => 'dns')),
	'the address is split into an action with no query and the fields that carry it');
check(DnsPublishBox::getFormParts('/admin/page') === array('/admin/page', array()), 'an address with no query carries nothing');
require_once(PathHelper::getIncludePath('includes/dns/dns_publish_box.php'));
$form_page = new class {
	public function getFormWriter($name, $options) { return new FormWriterV2HTML5($name, $options); }
};
ob_start();
dns_publish_box_chooser($form_page, array('show_chooser' => true, 'return_url' => '/profile/sites?dns_site=7&dns_provider=linode',
	'provider_options' => array('cloudflare' => 'Cloudflare', 'digitalocean' => 'DigitalOcean DNS'), 'provider_key' => 'cloudflare'));
$chooser = (string)ob_get_clean();
check(preg_match('/<form[^>]*action="\/profile\/sites"/', $chooser) === 1 && preg_match('/<input[^>]*name="dns_site"[^>]*value="7"/', $chooser) === 1,
	'the form carries which site it is about as a field', $chooser);
check(preg_match_all('/name="dns_provider"/', $chooser) === 1, 'and names the provider once, from the list', $chooser);

harness_finish();
