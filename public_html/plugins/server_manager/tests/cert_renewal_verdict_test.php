<?php
/** @joinery-test
 * name: cert_renewal_verdict
 * tier: safe
 * parallel: true
 * env: any
 * needs: []
 */

/**
 * "Expires in 20 days" does not say whether anything is broken — a healthy
 * 90-day certificate spends every day of its life expiring. The cert alert
 * decides that by working out when a standard ACME client would have replaced
 * the certificate (two thirds through its life) and comparing that to now.
 *
 * The arithmetic is load-bearing: get it wrong and the mail states with
 * confidence that renewal is overdue when it is not, or stays quiet while a
 * node drifts toward a hard outage. These cases pin it, including the real
 * ScrollDaddy certificate whose renewal date is independently known: Caddy's
 * own ARI window on that node opened 2026-08-31 00:42 UTC and its first failed
 * attempt was logged 2026-08-31 22:07 UTC. The agreement is to the day, not the
 * minute — a CA jitters each certificate's window, so only the day is stable.
 *
 * The trigger built on that arithmetic is pinned too: renewal more than a day
 * overdue is a problem on its own, and a www that reaches the origin without a
 * covering certificate is its own reason. The problem stored for the
 * certificate incident (mgn_cert_problem) is pinned from injected certificate
 * arrays; nothing here touches the network.
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

require_once(PathHelper::getIncludePath('plugins/server_manager/tasks/RunNodeUptimeChecks.php'));

$task = new RunNodeUptimeChecks();
$ref  = new ReflectionMethod('RunNodeUptimeChecks', 'renewal_due_ts');
$due = function (int $nb, int $na) use ($ref, $task) { return $ref->invoke($task, $nb, $na); };

$iss = new ReflectionMethod('RunNodeUptimeChecks', 'describe_issuer');
$issuer = function (array $cert) use ($iss, $task) { return $iss->invoke($task, $cert); };

$ver = new ReflectionMethod('RunNodeUptimeChecks', 'cert_alert_verdict');
$verdict = function (int $now, int $nb, int $na, int $warn = 21) use ($ver, $task) { return $ver->invoke($task, $now, $nb, $na, $warn); };

$gap = new ReflectionMethod('RunNodeUptimeChecks', 'www_coverage_gap');
$www_gap = function (?array $cert, string $www) use ($gap, $task) { return $gap->invoke($task, $cert, $www); };

section('A 90-day certificate is due for renewal 30 days before it expires');
$nb = strtotime('2026-07-02 21:58:46 UTC');
$na = strtotime('2026-09-30 21:58:45 UTC');
$d  = $due($nb, $na);
check($d !== null, 'a well-formed pair produces a renewal date');
check(gmdate('Y-m-d', $d) === '2026-08-31',
	'the ScrollDaddy cert was due 2026-08-31, matching Caddy\'s own ARI window',
	'got ' . gmdate('Y-m-d H:i', (int)$d));
check(($na - $d) === intdiv($na - $nb, 3),
	'the gap to expiry is exactly one third of the lifetime');

section('The proportion holds for lifetimes either side of 90 days');
$short_nb = strtotime('2026-09-01 00:00:00 UTC');
$short_na = $short_nb + (6 * 86400);          // a 6-day short-lived cert
check($due($short_nb, $short_na) === $short_na - (2 * 86400),
	'a 6-day certificate is due two days before expiry');
$year_nb = strtotime('2026-01-01 00:00:00 UTC');
$year_na = $year_nb + (390 * 86400);
check($due($year_nb, $year_na) === $year_na - intdiv(390 * 86400, 3),
	'a 390-day certificate is due 130 days before expiry');

section('A certificate whose dates make no sense produces no claim');
check($due(0, $na) === null, 'a missing notBefore yields null, not a guessed date');
check($due($na, $nb) === null, 'notBefore after notAfter yields null');
check($due($na, $na) === null, 'a zero-length lifetime yields null');

section('Overdue is measured from the renewal date, not the expiry date');
// The live case: 20 days still left on the clock, yet renewal is long overdue.
$now         = strtotime('2026-09-10 12:00:00 UTC');
$days_left   = (int)floor(($na - $now) / 86400);
$overdue     = (int)floor(($now - $d) / 86400);
check($days_left === 20, 'the certificate still has 20 days left', "days_left=$days_left");
check($overdue === 9, 'and renewal is nonetheless 9 days overdue', "overdue=$overdue");
check($overdue >= 0 && $days_left > 0,
	'so a cert can be both healthy-looking and provably not renewing — the case the alert exists for');

section('The alert triggers on renewal overdue, not only on expiry approaching');
// The ScrollDaddy cert again: due 2026-08-31, 21-day warn threshold.
$day = 86400;
check($verdict(strtotime('2026-08-30 12:00:00 UTC'), $nb, $na) === null,
	'the day before renewal is due there is nothing to say');
check($verdict($d + 12 * 3600, $nb, $na) === null,
	'twelve hours past due is inside the one-day grace, still nothing');
check($verdict($d + $day + 3600, $nb, $na) === 'overdue',
	'a day and an hour past due, with the same certificate on the wire, is overdue');
check($verdict(strtotime('2026-09-10 12:00:00 UTC'), $nb, $na) === 'overdue',
	'the live case (9 days overdue, 20 days left) alerts as overdue, nine days earlier than the expiry threshold');
// A replacement carries a fresh notBefore, so its own due date lies ahead:
// no fingerprint is needed to know the wire certificate is the new one.
$new_nb = strtotime('2026-09-01 00:00:00 UTC');
$new_na = $new_nb + 90 * $day;
check($verdict(strtotime('2026-09-10 12:00:00 UTC'), $new_nb, $new_na) === null,
	'a certificate renewed on time is quiet even though the old one would have been overdue');
// A 60-day lineage is due 20 days before expiry, so "25 days left, due in 5"
// is a real state (for a 90-day one, 25 days left is already 5 days overdue).
$sixty_nb = strtotime('2026-09-01 00:00:00 UTC');
$sixty_na = $sixty_nb + 60 * $day;
check($verdict($sixty_na - 25 * $day, $sixty_nb, $sixty_na) === null,
	'25 days left with renewal due in 5 is quiet');
check($verdict($sixty_na - 20 * $day, $sixty_nb, $sixty_na) === 'expiring',
	'20 days left (due today) falls under the 21-day threshold before the window has been missed by a day');
check($verdict($new_na - 25 * $day, $new_nb, $new_na) === 'overdue',
	'the same 25 days left on a 90-day lineage is 5 days overdue, and says so');
check($verdict($new_na - 20 * $day, 0, $new_na) === 'expiring',
	'with no usable issue date the expiry threshold is the only trigger, and it still fires');
check($verdict($new_na - 40 * $day, 0, $new_na) === null,
	'with no usable issue date and 40 days left there is nothing to say');
check($verdict($new_na + $day, $new_nb, $new_na) === 'overdue',
	'an expired certificate is reported as overdue (the mail headline says EXPIRED from days_left)');

section('www that reaches the origin uncovered is its own alert reason');
$apex_only = ['subject' => ['CN' => 'jeremytunnell.com'],
	'extensions' => ['subjectAltName' => 'DNS:jeremytunnell.com']];
$both      = ['subject' => ['CN' => 'jeremytunnell.com'],
	'extensions' => ['subjectAltName' => 'DNS:jeremytunnell.com, DNS:www.jeremytunnell.com']];
$wild      = ['subject' => ['CN' => '*.jeremytunnell.com'],
	'extensions' => ['subjectAltName' => 'DNS:*.jeremytunnell.com']];
$stranger  = ['subject' => ['CN' => 'developers.getjoinery.com'],
	'extensions' => ['subjectAltName' => 'DNS:developers.getjoinery.com']];
$r = $www_gap($apex_only, 'www.jeremytunnell.com');
check($r !== '' && strpos($r, 'www.jeremytunnell.com') === 0 && strpos($r, 'Strict') !== false,
	'a single-name apex certificate presented for www names www and says Strict would reject it', $r);
check($www_gap($both, 'www.jeremytunnell.com') === '', 'a certificate carrying www is quiet');
check($www_gap($wild, 'www.jeremytunnell.com') === '', 'a wildcard covering www is quiet');
check($www_gap($stranger, 'www.jeremytunnell.com') !== '',
	'the shared fallback certificate for another name is a gap, not a pass');
check($www_gap(null, 'www.jeremytunnell.com') === '',
	'a failed handshake says nothing: reachability is the uptime probe\'s job');

section('An origin answering with somebody else\'s certificate is its own problem');
$cn = new ReflectionMethod('RunNodeUptimeChecks', 'cert_names');
$up = new ReflectionMethod('RunNodeUptimeChecks', 'uncovered_problem');
$names = $cn->invoke($task, $stranger);
check($names === ['developers.getjoinery.com'], 'the names a certificate carries are read once, CN and SANs deduplicated', implode(',', $names));
check($cn->invoke($task, $both) === ['jeremytunnell.com', 'www.jeremytunnell.com'], 'and every SAN is listed');
$p = $up->invoke($task, 'getjoinery.com', $names);
check($p['reason'] === 'uncovered' && strpos($p['title'], 'does not cover getjoinery.com') !== false, 'the title names the uncovered host', $p['title']);
check(strpos($p['detail']['Presented'], 'certificate for developers.getjoinery.com, not for getjoinery.com; Strict would take the site down') !== false,
    'it says which names were presented, which was wanted, and that Strict would take the site down');
check(strpos($p['detail']['Fix'], 'issue_origin_cert.sh getjoinery.com') !== false, 'and names the tool that fixes it');
check(strpos($up->invoke($task, 'h.example', [])['detail']['Presented'], 'no name at all') !== false, 'a certificate with no names is said plainly');
// The check itself: a foreign certificate is recorded as the problem and its expiry is not stored.
$src = (string)file_get_contents(PathHelper::getIncludePath('plugins/server_manager/tasks/RunNodeUptimeChecks.php'));
$fn = '';
if (preg_match('/private function check_cert_expiry\(.*?\n\t\}\n/s', $src, $m)) { $fn = $m[0]; }
$uncovered_at = strpos($fn, 'uncovered_problem');
$store_at     = strpos($fn, "set('mgn_cert_expiry_ts'");
check($uncovered_at !== false && $store_at !== false && $uncovered_at < $store_at,
    'a certificate that does not cover the name is recorded before, and instead of, storing an expiry that is not this node\'s');
check(strpos($src, 'EmailSender') === false, 'the uptime task mails nothing: what it finds is an incident');

section('An expiring or unrenewed certificate is described from what was served');
$ep = new ReflectionMethod('RunNodeUptimeChecks', 'expiry_problem');
$served = ['validFrom_time_t' => $nb, 'validTo_time_t' => $na, 'serialNumberHex' => 'AB12',
	'issuer' => ['O' => "Let's Encrypt", 'CN' => 'YE2']];
$p = $ep->invoke($task, 'scrolldaddy.app', $served, 'overdue', '', strtotime('2026-09-10 12:00:00 UTC'));
check($p['reason'] === 'overdue' && $p['title'] === 'TLS certificate renewal is overdue' && $p['not_after'] === $na,
	'overdue, with when it expires for the severity', json_encode([$p['reason'], $p['title']]));
check($p['detail']['Renewal due'] === '2026-08-31 ' . gmdate('H:i', $d) . ' UTC' && strpos($p['detail']['Renewal'], 'Overdue') === 0
	&& $p['detail']['Issuer'] === "Let's Encrypt YE2" && $p['detail']['Serial'] === 'AB12',
	'the diagnosis: renewal due, overdue, issuer, serial', json_encode($p['detail']));
$p = $ep->invoke($task, 'scrolldaddy.app', $served, 'overdue', '', $na + 86400 * 2);
check($p['reason'] === 'expired' && $p['title'] === 'The TLS certificate has expired', 'past its expiry it says expired');
$p = $ep->invoke($task, 'jeremytunnell.com', $served, null, 'www.jeremytunnell.com is not covered by the origin certificate; Strict would reject it',
	strtotime('2026-08-01 00:00:00 UTC'));
check($p['reason'] === 'www' && strpos($p['detail']['www'], 'issue_origin_cert.sh jeremytunnell.com') !== false,
	'a healthy certificate that leaves www uncovered is its own problem, with the fix');
$p = $ep->invoke($task, 'x.example', ['validTo_time_t' => $na], 'expiring', '', $na - 10 * 86400);
check(strpos($p['detail']['Renewal'], 'no usable issue date') !== false && !isset($p['detail']['Renewal due']),
	'with no usable issue date it claims nothing about renewal');

section('The issuer reads as a name a person recognises');
check($issuer(['issuer' => ['O' => "Let's Encrypt", 'CN' => 'YE2']]) === "Let's Encrypt YE2",
	'organisation and common name are joined');
check($issuer(['issuer' => ['CN' => 'YE2']]) === 'YE2', 'a CN alone is enough');
check($issuer(['issuer' => ['O' => 'ACME', 'CN' => 'ACME']]) === 'ACME',
	'a repeated value is not printed twice');
check($issuer([]) === '', 'no issuer fields yields an empty string, and the line is dropped');

section('An origin still on its placeholder is its own problem, timed from when it was first seen (B112)');
// The placeholder names the site (apex and www), so it covers the name; only
// its issuer gives it away. A real one, minted the way _placeholder_cert.sh
// mints it, read back the way the check reads a served certificate.
$ph_key  = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$ph_csr  = openssl_csr_new(['commonName' => 'placeholder.example'], $ph_key);
$ph_cert = openssl_x509_parse(openssl_csr_sign($ph_csr, null, $ph_key, 3650));
$ss = new ReflectionMethod('RunNodeUptimeChecks', 'is_self_signed');
check($ss->invoke($task, $ph_cert) === true, 'a self-signed certificate (issuer is subject) reads as the placeholder');
check($ss->invoke($task, ['subject' => ['CN' => 'a.example'], 'issuer' => ['O' => "Let's Encrypt", 'CN' => 'YE2']]) === false,
	'one a certificate authority signed does not');
check($ss->invoke($task, []) === false, 'and a certificate with no subject claims nothing');
check(RunNodeUptimeChecks::placeholder_since(null, 1000) === 1000, 'first seen now when nothing was stored');
check(RunNodeUptimeChecks::placeholder_since(['reason' => 'placeholder', 'since' => 400], 1000) === 400,
	'first seen when the stored problem says, while it is still the placeholder');
check(RunNodeUptimeChecks::placeholder_since(['reason' => 'overdue'], 1000) === 1000, 'another problem before it starts the clock now');
$pp = new ReflectionMethod('RunNodeUptimeChecks', 'placeholder_problem');
$p = $pp->invoke($task, 'site.example', strtotime('2026-10-24 21:08:00 UTC'), false);
check($p['reason'] === 'placeholder' && $p['since'] === strtotime('2026-10-24 21:08:00 UTC')
	&& strpos($p['title'], 'placeholder certificate for site.example') !== false, 'the problem names the host and when it was first seen', $p['title']);
check(strpos($p['detail']['Fix'], '/var/www/html/*/maintenance_scripts/sysadmin_tools/setup_ssl.sh site.example') !== false,
	'a site on its own server is fixed with its own setup_ssl.sh');
check(strpos($pp->invoke($task, 'site.example', 1, true)['detail']['Fix'],
	"On the site's host: sudo bash /opt/joinery-agent/tree/maintenance_scripts/sysadmin_tools/setup_ssl.sh site.example") !== false,
	'a site in a container, with the setup_ssl.sh its host has (the agent\'s bundle)');
$ph_at    = strpos($fn, 'is_self_signed');
check($ph_at !== false && $store_at !== false && $ph_at < $store_at,
	'the placeholder is recorded before, and instead of, storing its ten-year expiry');

section('A site whose machine moved is asked at its new address, and its record follows only on proof (card 415)');
// Addresses kept for documentation: no server holds one, and whose an address is gets looked up.
$moved = function (array $over = []) {
	$n = new ManagedNode();
	foreach ($over + ['mgn_slug' => 'moved', 'mgn_host' => '198.51.100.14', 'mgn_web_root' => '/var/www/html/moved/public_html',
			'mgn_addresses' => json_encode(['10.0.0.5', '2600:3c03::2000:a7ff:fe3f:a8c5', '203.0.113.12'])] as $k => $v) {
		$n->set($k, $v);
	}
	return $n;
};
check($moved()->moved_address() === '203.0.113.12', 'the first public address of the same family is the one to try');
check($moved(['mgn_host' => '2600:3c02::1'])->moved_address() === '2600:3c03::2000:a7ff:fe3f:a8c5', 'and an IPv6 record looks for an IPv6 one');
foreach ([
	'the address on record is still the machine\'s'          => ['mgn_host' => '203.0.113.12'],
	'the same IPv6 address in another spelling'              => ['mgn_host' => '2600:3c03:0:0:2000:a7ff:fe3f:a8c5'],
	'the record is a host name'                              => ['mgn_host' => 'moved.example'],
	'the record is a private address'                        => ['mgn_host' => '10.1.1.1'],
	'the machine reports no public address (behind NAT)'     => ['mgn_addresses' => json_encode(['10.0.0.5'])],
	'it reports none of the same family'                     => ['mgn_addresses' => json_encode(['2600:3c03::1'])],
	'it has reported nothing'                                => ['mgn_addresses' => null],
	'the site is a container, whose address is its host\'s' => ['mgn_container_name' => 'moved'],
	'it is placed on a host record'                          => ['mgn_mgh_managed_host_id' => 7],
	'it is a machine with no site of its own'                => ['mgn_web_root' => ''],
	'a member added it, and its word never moves it'         => ['mgn_owner_usr_user_id' => 5],
] as $why => $over) {
	check($moved($over)->moved_address() === null, 'nothing to follow: ' . $why, json_encode($moved($over)->moved_address()));
}

$follow = new ReflectionMethod('RunNodeUptimeChecks', 'follow_moved_address');
$asked = [];
$served = null;
$at_record = null;
RunNodeUptimeChecks::$peer_cert_for = function (string $ip, string $sni, bool $trusted) use (&$asked, &$served, &$at_record) {
	$asked[] = [$ip, $sni, $trusted];
	return $ip === '198.51.100.14' ? $at_record : $served;
};
$n = $moved();
check($follow->invoke($task, $n, 'moved.example') === false && $n->get('mgn_host') === '198.51.100.14',
	'an address that serves no trusted certificate changes nothing: a server may name another\'s');
check($asked === [['198.51.100.14', 'moved.example', false], ['203.0.113.12', 'moved.example', true]],
	'the address on record is asked first, then the reported one, for a certificate this server trusts', json_encode($asked));
$served = ['subject' => ['CN' => 'other.example'], 'extensions' => ['subjectAltName' => 'DNS:other.example']];
check($follow->invoke($task, $n, 'moved.example') === false && $n->get('mgn_host') === '198.51.100.14', 'nor does another site\'s certificate');
$served = ['subject' => ['CN' => 'moved.example'], 'extensions' => ['subjectAltName' => 'DNS:moved.example, DNS:www.moved.example']];
$at_record = $served;
$asked = [];
check($follow->invoke($task, $n, 'moved.example') === false && $n->get('mgn_host') === '198.51.100.14' && count($asked) === 1,
	'while the address on record still serves the site it stays: the report may be older than the record (a switch-over)', json_encode($asked));
$at_record = ['subject' => ['CN' => 'someone.example'], 'extensions' => ['subjectAltName' => 'DNS:someone.example']];
check($follow->invoke($task, $n, 'moved.example') === true && $n->get('mgn_host') === '203.0.113.12', 'the site\'s own certificate moves the record');
$asked = [];
check($follow->invoke($task, $n, 'moved.example') === false && $asked === [], 'after which nothing more is asked');
RunNodeUptimeChecks::$peer_cert_for = null;
$follow_at = strpos($fn, 'follow_moved_address');
$fetch_at  = strpos($fn, 'fetch_peer_cert($host');
check($follow_at !== false && $fetch_at !== false && $follow_at < $fetch_at, 'the check follows the move before it reads the certificate');

harness_finish();
