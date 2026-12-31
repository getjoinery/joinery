<?php
/** @joinery-test
 * name: domain_editor_stepup_js
 * tier: safe
 * parallel: true
 * env: any
 * needs: [node]
 * covers: [public_html/plugins/mailbox/assets/admin_domains.js, public_html/assets/js/passkeys.js]
 */
/**
 * PURPOSE: how the mail domain editor confirms a protection change
 * (assets/admin_domains.js). The passkeys that can answer are named first; a
 * person who has none with them, or no passkey at all, goes on to the server's
 * own page with the change; a prompt that fails is asked about, and never
 * sends the form by itself.
 *
 * Runs the real file and the real passkeys.js under node with a stand-in
 * browser, form and server.
 *
 * Run:  php plugins/mailbox/tests/domain_editor_stepup_js_test.php
 *
 * @version 1.0
 */
require_once(__DIR__ . '/../../../tests/lib/harness.php');
harness_boot();

$driver = <<<'JS'
const fs = require('fs'), vm = require('vm');
const passkeys = fs.readFileSync(process.argv[2], 'utf8'), editor = fs.readFileSync(process.argv[3], 'utf8');
async function save(o) {
  o = Object.assign({ level: 'private', names: true, retry: false, refuse: false, enrolled: true }, o);
  const log = [], texts = [], on = {};
  const button = { type: 'submit', disabled: false, textContent: 'Save' };
  const form = {
    elements: [button], addEventListener: (type, fn) => { (on[type] = on[type] || []).push(fn); },
    submit: () => log.push('sent'),
    querySelector: (q) => (q.indexOf(':checked') !== -1 ? { value: o.level } : { checked: false }),
  };
  const document = {
    cookie: '', visibilityState: 'visible', readyState: 'complete', hasFocus: () => true, addEventListener: () => {}, getElementById: () => null,
    querySelector: (q) => (q.indexOf('domain_form') !== -1 ? form : null), querySelectorAll: () => [],
  };
  const credential = { id: 'AQID', rawId: new Uint8Array([1, 2, 3]).buffer, type: 'public-key',
    response: { clientDataJSON: new ArrayBuffer(1), authenticatorData: new ArrayBuffer(1), signature: new ArrayBuffer(1) } };
  const window = { PublicKeyCredential: function () {}, addEventListener: () => {} };
  window.joineryApi = { post: async (a) => {
    log.push(a);
    if (a === 'passkey_stepup_options' && !o.enrolled) throw new Error('No passkey on this account.');
    return a === 'passkey_stepup_options' ? { options: { challenge: 'AAAA', allowCredentials: [{ type: 'public-key', id: 'AQID' }] }, passkeys: ['Phone'] } : { verified: true };
  } };
  window.JoineryModal = { confirmAsync: async (text, labels) => {
    const naming = labels.confirmLabel === 'Use a passkey';
    log.push(naming ? 'names' : 'question'); texts.push(text + ' [' + labels.confirmLabel + ']');
    return naming ? o.names : o.another === true;
  } };
  const get = async () => { log.push('prompt'); if (o.refuse) { const e = new Error('raw'); e.name = 'NotAllowedError'; throw e; } return credential; };
  const store = {};
  const box = { window, document, navigator: { credentials: { create: get, get } }, performance, console, Uint8Array, atob, btoa, setTimeout,
    localStorage: { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = v; } },
    location: { pathname: '/p' }, fetch: async () => ({}),
    joineryPageData: () => ({ ceremony: { current_rank: 0, current_level: 'standard', current_relay: false, current_send: false, relay_name: 'relay', send_name: 'send' } }) };
  Object.defineProperty(box, 'JoineryPasskeys', { get: () => window.JoineryPasskeys });
  box.JoineryModal = window.JoineryModal; window.joineryPageData = box.joineryPageData;
  vm.createContext(box); vm.runInContext(passkeys, box); vm.runInContext(editor, box);
  let held = false;
  const e = { defaultPrevented: false, target: form, submitter: button, preventDefault() { held = true; this.defaultPrevented = true; } };
  on.submit.forEach((fn) => fn(e));
  await new Promise((r) => setTimeout(r, 30));
  return { log, held, texts, button: button.disabled ? 'off' : button.textContent };
}
(async () => {
  console.log(JSON.stringify({
    confirmed: await save({}), another_way: await save({ names: false }), none: await save({ enrolled: false }),
    failed: await save({ refuse: true }), failed_other: await save({ refuse: true, another: true }), unchanged: await save({ level: 'standard' }),
  }));
})();
JS;
$file = tempnam(sys_get_temp_dir(), 'des');
file_put_contents($file, $driver);
harness_defer(function () use ($file) { @unlink($file); });
$raw = (string)shell_exec('node ' . escapeshellarg($file) . ' ' . escapeshellarg(PathHelper::getIncludePath('assets/js/passkeys.js'))
	. ' ' . escapeshellarg(PathHelper::getIncludePath('plugins/mailbox/assets/admin_domains.js')) . ' 2>&1');
$said = json_decode($raw, true);
check(is_array($said) && count($said) === 6, 'every case ran', substr($raw, 0, 600));
$log = fn(string $case): array => $said[$case]['log'] ?? array();
$told = fn(string $case): string => json_encode($said[$case] ?? null);

section('A protection change is confirmed before it is sent');
check($log('confirmed') === array('passkey_stepup_options', 'names', 'passkey_stepup_options', 'prompt', 'passkey_stepup_verify', 'sent'),
	'the passkeys are named, one answers, the server accepts it, and the form goes', $told('confirmed'));
check(($said['unchanged']['held'] ?? null) === false && $log('unchanged') === array(), 'a save that changes no protection asks nothing', $told('unchanged'));

section('Another way');
check($log('another_way') === array('passkey_stepup_options', 'names', 'sent'),
	'a person with none of them there goes on to the server\'s page, asked once', $told('another_way'));
check($log('none') === array('passkey_stepup_options', 'sent'), 'so does an account with no passkey, asked nothing', $told('none'));

section('A prompt that fails');
check(end($said['failed']['log']) === 'question' && ($said['failed']['button'] ?? '') === 'Save',
	'the form stays, and Save works again', $told('failed'));
check(strpos(implode(' ', $said['failed']['texts'] ?? array()), '[Confirm another way]') !== false
	&& strpos(implode(' ', $said['failed']['texts'] ?? array()), 'NotAllowedError') === false,
	'the other way is offered in plain words', $told('failed'));
check(array_slice($log('failed_other'), -2) === array('question', 'sent'), 'and taken when the person says so', $told('failed_other'));

harness_finish();
