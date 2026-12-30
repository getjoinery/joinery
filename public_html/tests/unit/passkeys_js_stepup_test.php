<?php
/** @joinery-test
 * name: passkeys_js_stepup
 * tier: safe
 * parallel: true
 * env: any
 * needs: [node]
 * covers: [public_html/assets/js/passkeys.js]
 */
/**
 * PURPOSE: what a person is told before a passkey is asked for to confirm a
 * sensitive change (JoineryPasskeys.stepUp(), assets/js/passkeys.js). The
 * browser's own prompt names no passkey, so one on another device, or a key
 * that was reset, only fails there. The page says their names first, until one
 * of them has answered in this browser.
 *
 * Runs the real file under node with a stand-in browser.
 *
 * Run:  php tests/unit/passkeys_js_stepup_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../lib/harness.php');
harness_boot();

$driver = <<<'JS'
const fs = require('fs'), vm = require('vm');
const src = fs.readFileSync(process.argv[2], 'utf8');
const KEY = 'AQIDBAUG', OTHER = 'BwgJCgsM';
// One browser: its storage outlives a page, everything else is per call.
function browser(o) {
  o = Object.assign({ storage: {}, names: ['Phone', 'Blue key'], ids: [KEY, OTHER], answer: 'yes', key: KEY, dialogOpen: false }, o);
  const log = [];
  const credential = { id: o.key, rawId: Uint8Array.from(Buffer.from(o.key, 'base64url')).buffer, type: 'public-key',
    response: { clientDataJSON: new ArrayBuffer(1), authenticatorData: new ArrayBuffer(1), signature: new ArrayBuffer(1) } };
  const window = { PublicKeyCredential: function () {} };
  window.joineryApi = { post: async (a) => { log.push(a); return a === 'passkey_stepup_options'
    ? { options: { challenge: 'AAAA', allowCredentials: o.ids.map((id) => ({ type: 'public-key', id })) }, passkeys: o.names, unfamiliar: 'UNFAMILIAR' } : { verified: true }; } };
  window.JoineryModal = { confirmAsync: async (text) => { log.push('dialog'); log.text = text; return o.answer === 'yes'; } };
  const localStorage = o.storage === null
    ? { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); } }
    : { getItem: (k) => (k in o.storage ? o.storage[k] : null), setItem: (k, v) => { o.storage[k] = v; } };
  const get = async () => { log.push('prompt'); if (o.refuse) { const e = new Error('raw'); e.name = 'NotAllowedError'; throw e; } return credential; };
  vm.runInNewContext(src, { window, localStorage, navigator: { credentials: { create: get, get } }, performance, console, Uint8Array, atob, btoa, setTimeout,
    location: { pathname: '/p' }, fetch: async () => ({}),
    document: { cookie: '', hasFocus: () => true, visibilityState: 'visible', addEventListener: () => {},
      querySelector: (q) => (q === 'dialog[open]' && o.dialogOpen ? {} : null) } });
  return { log, run: async (named) => { try { await window.JoineryPasskeys.stepUp(named); return 'confirmed'; } catch (e) { return e.name; } } };
}
(async () => {
  const out = {};
  const go = async (name, o, named) => { const b = browser(o); const end = await b.run(named); out[name] = { end, log: b.log.slice(), text: b.log.text || '' }; };
  const storage = {};
  await go('first', { storage });
  await go('second', { storage });
  await go('other_account', { storage, ids: ['DQ4PEBES'] , key: 'DQ4PEBES', names: ['Hers'] });
  await go('fails', { storage, refuse: true });
  await go('after_failure', { storage });
  await go('another_way', { answer: 'no' });
  await go('named', {}, true);
  await go('dialog_open', { dialogOpen: true });
  await go('no_storage', { storage: null });
  await go('no_names', { names: [] });
  await go('bad_storage', { storage: { joinery_passkeys_answered: '{"a":1}' } });
  console.log(JSON.stringify(out));
})();
JS;
$file = tempnam(sys_get_temp_dir(), 'pks');
file_put_contents($file, $driver);
harness_defer(function () use ($file) { @unlink($file); });
$raw = (string)shell_exec('node ' . escapeshellarg($file) . ' ' . escapeshellarg(PathHelper::getIncludePath('assets/js/passkeys.js')) . ' 2>&1');
$said = json_decode($raw, true);
check(is_array($said) && count($said) === 11, 'every case ran', substr($raw, 0, 400));
$is = function (string $case, string $end, array $log) use ($said): bool {
	return ($said[$case]['end'] ?? '') === $end && ($said[$case]['log'] ?? null) === $log;
};
$told = function (string $case) use ($said): string { return json_encode($said[$case] ?? null); };
$direct = array('passkey_stepup_options', 'prompt', 'passkey_stepup_verify');
$asked = array('passkey_stepup_options', 'dialog', 'passkey_stepup_options', 'prompt', 'passkey_stepup_verify');

section('A browser no passkey of the account has answered in');
check($is('first', 'confirmed', $asked), 'the passkeys are named before the prompt, which then gets a fresh challenge', $told('first'));
check(strpos($said['first']['text'] ?? '', "\u{2022} Phone\n\u{2022} Blue key\n") !== false && strpos($said['first']['text'] ?? '', 'UNFAMILIAR') !== false,
	'by name, with what a key\'s own refusal means', $told('first'));
check($is('another_way', 'NotAllowedError', array('passkey_stepup_options', 'dialog')), 'choosing another way opens no prompt, and is a refusal to the caller', $told('another_way'));

section('Once one has answered there');
check($is('second', 'confirmed', $direct), 'the next confirmation goes straight to the prompt', $told('second'));
check($is('other_account', 'confirmed', $asked), 'but not for another account\'s passkeys', $told('other_account'));
check($is('fails', 'NotAllowedError', array('passkey_stepup_options', 'prompt')), 'a prompt that fails is a refusal', $told('fails'));
check($is('after_failure', 'confirmed', $asked), 'and the names are back the next time', $told('after_failure'));

section('Where there is nothing to say, or no room for it');
check($is('named', 'confirmed', $direct), 'a page that named them itself asks nothing twice', $told('named'));
check($is('dialog_open', 'confirmed', $direct), 'an open dialog is not written over', $told('dialog_open'));
check($is('no_names', 'confirmed', $direct), 'no passkey that can confirm: nothing to name', $told('no_names'));
check($is('no_storage', 'confirmed', $asked), 'a browser that keeps nothing is told every time', $told('no_storage'));
check($is('bad_storage', 'confirmed', $asked), 'and a spoilt list is no list', $told('bad_storage'));

harness_finish();
