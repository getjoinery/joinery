<?php
/** @joinery-test
 * name: vault_one_time_code
 * tier: safe
 * parallel: true
 * env: any
 * needs: [node]
 * covers: [plugins/vault/assets/js/vault-manager.js]
 */
/**
 * The password manager's one-time codes, by running the page's own code
 * (the TOTP section of vault-manager.js) under node with a stand-in document.
 *
 * RFC 6238's published values say what the code is at a given moment, for each
 * of the three hashes and for eight digits. Beside them: an otpauth address
 * gives the code its parameters describe, a key keeps working however a person
 * spaced it, what is not a key says so, and the countdown follows the period.
 *
 * Run: php plugins/vault/tests/one_time_code_test.php
 */

require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$driver = <<<'JS'
const fs = require('fs');
const src = fs.readFileSync(process.argv[2], 'utf8');
const from = src.indexOf('function appendTotp('), to = src.indexOf('// Clipboard - copy');
const section = src.slice(from, src.lastIndexOf('// ====', to));

function element() {
	return { textContent: '', className: '', kids: [], appendChild(k) { this.kids.push(k); return k; } };
}
const document = { createElement: element, body: { contains: () => true } };
const iconBtn = (label) => { const b = element(); b.button = label; return b; };
let now = 0;
const appendTotp = new Function('document', 'iconBtn', 'copyValue', 'setInterval', 'clearInterval', 'Date',
	section + '\nreturn appendTotp;')(document, iconBtn, () => {}, () => 1, () => {}, { now: () => now * 1000 });

(async () => {
	const out = [];
	for (const [seed, at] of JSON.parse(process.argv[3])) {
		now = at;
		const box = element();
		appendTotp(box, seed);
		await new Promise((done) => setTimeout(done, 20));
		const wrap = box.kids[0].kids[1];
		out.push([wrap.kids[0].textContent, wrap.kids[1].textContent, wrap.kids.some((k) => k.button === 'Copy')]);
	}
	console.log(JSON.stringify(out));
})();
JS;

// RFC 6238's test secrets: the digits 1 to 0 repeated to each hash's length.
$b32 = function (string $bytes): string {
	$bits = '';
	foreach (str_split($bytes) as $c) $bits .= sprintf('%08b', ord($c));
	$out = '';
	foreach (str_split($bits, 5) as $five) $out .= 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[bindec(str_pad($five, 5, '0'))];
	return $out;
};
$key1   = $b32('12345678901234567890');
$key256 = $b32('12345678901234567890123456789012');
$key512 = $b32('1234567890123456789012345678901234567890123456789012345678901234');
$spaced = strtolower(trim(chunk_split($key1, 4, ' ')));

// label => [the entry's key, the moment, the code shown, the countdown shown]
$cases = array(
	'a bare key' => array($key1, 59, '287 082', '1s'),
	'the same key at the start of a step' => array($key1, 60, '359 152', '30s'),
	'typed in lower case with spaces' => array($spaced, 59, '287 082', '1s'),
	'typed with dashes' => array(str_replace(' ', '-', $spaced), 59, '287 082', '1s'),
	'padded, as some sites print it' => array($b32('1234567890123456') . '======', 59, null, '1s'),
	'an address with only a secret' => array("otpauth://totp/Example:me@example.com?secret=$key1&issuer=Example", 59, '287 082', '1s'),
	'an address with eight digits' => array("otpauth://totp/Example?secret=$key1&digits=8", 59, '9428 7082', '1s'),
	'eight digits keep a leading zero' => array("otpauth://totp/Example?secret=$key1&digits=8", 1111111109, '0708 1804', '1s'),
	'an address with SHA-256' => array("otpauth://totp/Example?secret=$key256&digits=8&algorithm=SHA256", 59, '4611 9246', '1s'),
	'an address with SHA-512' => array("otpauth://totp/Example?algorithm=SHA512&digits=8&period=30&secret=$key512", 59, '9069 3936', '1s'),
	// With a 60-second step, second 119 is still step 1, whose code RFC 6238 gives for second 59 of a 30-second one.
	'an address with a 60-second period' => array("otpauth://totp/Example?secret=$key1&period=60", 119, '287 082', '1s'),
	'its countdown runs from 60' => array("otpauth://totp/Example?secret=$key1&period=60", 70, '287 082', '50s'),
	'an address whose secret is written loosely' => array('OTPAUTH://TOTP/Example?Secret=' . rawurlencode($spaced), 59, '287 082', '1s'),
	'a character no key has' => array(substr($key1, 0, -1) . '1', 59, 'bad key', ''),
	'words' => array('ask Sam for it!', 59, 'bad key', ''),
	'an address with no secret' => array('otpauth://totp/Example?issuer=Example', 59, 'bad key', ''),
	'an address for counted codes' => array("otpauth://hotp/Example?secret=$key1&counter=1", 59, 'bad key', ''),
	'an address with a hash nobody can work' => array("otpauth://totp/Example?secret=$key1&algorithm=MD5", 59, 'bad key', ''),
	'an address with a period of nothing' => array("otpauth://totp/Example?secret=$key1&period=0", 59, 'bad key', ''),
);

$dir = harness_scratch_dir('vault_one_time_code');
file_put_contents($dir . '/driver.js', $driver);
$inputs = array();
foreach ($cases as $case) $inputs[] = array($case[0], $case[1]);
$raw = (string)shell_exec('node ' . escapeshellarg($dir . '/driver.js') . ' '
	. escapeshellarg(PathHelper::getIncludePath('plugins/vault/assets/js/vault-manager.js')) . ' '
	. escapeshellarg(json_encode($inputs)) . ' 2>&1');
$shown = json_decode($raw, true);

section('What the entry shows');
check(is_array($shown) && count($shown) === count($cases), 'the page\'s code runs under node', substr($raw, 0, 500));
$i = 0;
foreach ($cases as $label => $case) {
	list($code, $countdown, $copy) = $shown[$i++] ?? array(null, null, null);
	if ($case[2] === 'bad key') {
		check($code === 'bad key' && !$copy, $label . ': bad key, and nothing to copy', json_encode(array($code, $countdown, $copy)));
	} else {
		check(($case[2] === null ? preg_match('/^\d{3} \d{3}$/', (string)$code) === 1 : $code === $case[2]) && $countdown === $case[3] && $copy,
			$label, json_encode(array($code, $countdown, $copy)));
	}
}

harness_finish();
