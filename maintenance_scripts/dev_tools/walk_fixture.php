#!/usr/bin/env php
<?php
/**
 * Dev walk fixtures (specs/dev_walk_fixtures.md): a test account for an
 * acceptance walk in the MCP browser, cheap to remake whenever the browser
 * (and with it the account's virtual passkey) is reset.
 *
 * Usage:
 *   php walk_fixture.php create <purpose> [--messages=N] [--permission=P] [--fortress]
 *   php walk_fixture.php deliver <purpose> <N> <tag>
 *   php walk_fixture.php deliver-relay <purpose> <N> <tag> [--parts=P]
 *   php walk_fixture.php deliver-docs <purpose> <tag>
 *   php walk_fixture.php approve-device <purpose> <link code>
 *   php walk_fixture.php add-rule <purpose> <subject word> [--forward=ADDRESS]
 *   php walk_fixture.php retire-key <purpose>
 *   php walk_fixture.php ai-on <purpose> <model origin>
 *   php walk_fixture.php retire <purpose>
 *   php walk_fixture.php status <purpose>
 *
 * Use the session's own name as the purpose (`create public-html-d7`): each
 * session has its own browser (the MCP runs --isolated) and its own fixture,
 * so no session retires another's.
 *
 * A fixture is the user claude-walk-<purpose>@example.com (permission 5 unless
 * --permission says otherwise), the domain claude-walk-<purpose>.example they
 * own, at Standard, and its store mailbox box@ granted to them alone. `create`
 * retires the purpose's previous fixture first, delivers N messages (default
 * 2, each with a PDF and an inline image), sets a fresh random password and
 * leaves it for the browser in a 0600 handoff file, WALK_HANDOFF, which
 * walk_vault.js reads (never printed; delete it once the browser step ran).
 * Every run deletes a handoff older than five minutes. `create` also copies
 * walk_vault.js to WALK_SCRIPT: the MCP browser loads script files only from
 * /tmp/playwright-mcp or the web root. It also retires every claude-walk
 * fixture older than PRUNE_DAYS: sessions come and go (a reboot starts all
 * new ones), so nothing else would.
 *
 * `deliver-relay` sends the messages the way a relay that fronts the mailbox
 * would (specs/client_custody_mail.md WP7): the relay program is built from the
 * tree and run on each message with a routing map holding the recipient entry
 * RelayMapExporter would push to a current relay, and the spool entry it writes
 * is stored by RelaySpoolConsumer's own ingest step. At Fortress that is the
 * browser's format, stored pending for the owner's browser to parse. It turns
 * the fixture domain's Seal at the relay add-on on (the relay seals Fortress
 * mail only under it). --parts=P adds P more PDF attachments to each message.
 *
 * `--fortress` makes the fixture a phone-app one (specs/fortress_mobile_apps.md):
 * the user's `mail` vault is made from a keypair this script mints, the domain
 * is at Fortress, and the vault's secret stays in a 0600 file, APP_KEYFILE
 * (with the account's password, for the app to sign in with), so no browser
 * is needed: `approve-device` does what the link page does for a signed-in
 * app's enrollment — seals the mail secret to the device key and approves
 * the bound link as the fixture user. `create` without --fortress removes a
 * purpose's key file. For the gates' other legs: `add-rule` makes a mail rule
 * on the mailbox (subject contains the word: star it, or forward it with the
 * forwarding acknowledged); `retire-key` does what a mail key rotation does to
 * devices (a new mail keypair in the key file, the scope taken off every
 * device); `ai-on` turns AI on for the domain, registers the model origin and
 * makes the triage and security-scan recipes for the mailbox.
 *
 * Refuses without the `debug` setting: it makes an admin account, so it never
 * runs on production.
 *
 * @version 1.9 - a --fortress fixture has an authenticator, which a vault holder owes before the app opens;
 *   approve-device confirms that second factor first, as the link page asks
 * @version 1.8 - deliver-docs reads its documents from tests/unit/fixtures/doc_text
 * @version 1.7 - the handoff names the site (base), so walk_vault.js signs in where the account was made; create marks the user past the setup wizard (markPastOnboarding: dismissed was not enough, every
 *   step must be seen); deliver-docs (a .docx, an .xlsx, a Word 97 .doc and a PDF): one message carrying a Word file, a workbook and a PDF (the mail reader's
 *   document preview and Open in editor walks)
 * @version 1.6 - add-rule --forward also confirms the destination, as its owner following the link would
 * @version 1.5 - approve-device hands over the X-Wing seed itself, as the browser does; deliver-relay
 *   stands in a relay at SEALS_POST_QUANTUM (post_quantum_sealing WP5/WP6)
 * @version 1.4 - add-rule, retire-key, ai-on: the phone gates' rule, rotation and AI legs
 * @version 1.3 - --fortress (a known-key mail vault, no browser) and approve-device, for the phone apps' gates
 * @version 1.2 - deliver-relay: through the relay program and the pull's ingest step
 * @version 1.1 - the handoff carries the email (walk_vault.js signs in at /login);
 *   create prunes fixtures older than PRUNE_DAYS
 * @version 1.0
 */

$bootstrap_path = __DIR__ . '/../../public_html/includes/PathHelper.php';
if (!file_exists($bootstrap_path)) {
	fwrite(STDERR, "ERROR: Cannot find PathHelper.php at: $bootstrap_path\n");
	exit(2);
}
require_once($bootstrap_path);
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));

const WALK_HANDOFF = '/tmp/playwright-mcp/walk-handoff.json';
const WALK_HANDOFF_MAX_AGE = 300;
const WALK_SCRIPT = '/tmp/playwright-mcp/walk_vault.js';
const PRUNE_DAYS = 7;
const APP_KEYFILE = '/tmp/joinery-app-fortress-%s.json';

function walk_fail(string $message): void {
	fwrite(STDERR, 'walk_fixture: ' . $message . "\n");
	exit(1);
}

function walk_names(string $purpose): array {
	if (!preg_match('/^[a-z0-9][a-z0-9-]{0,30}$/', $purpose)) {
		walk_fail('a purpose is 1-31 lower-case letters, digits or hyphens: ' . $purpose);
	}
	return array('email' => 'claude-walk-' . $purpose . '@example.com', 'domain' => 'claude-walk-' . $purpose . '.example');
}

function walk_user(string $email): ?User {
	foreach (new MultiUser(array('usr_email' => $email)) as $u) {
		return $u;
	}
	return null;
}

function walk_domain(string $name): ?InboundEmailDomain {
	$domain = InboundEmailDomain::GetByDomain($name);
	return $domain ? $domain : null;
}

/**
 * A message with a plain and an HTML body, an inline image and a PDF named
 * after $word, plus $extra more PDFs (a message with many parts).
 */
function walk_raw(string $address, string $subject, string $word, int $extra = 0): array {
	$mid = '<walk-' . bin2hex(random_bytes(6)) . '@elsewhere.example>';
	$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
	$line = 'The ' . $word . ' figures for the quarter are attached. ';
	return array($mid, implode("\r\n", array(
		'From: "Walk Sender" <sender@elsewhere.example>', 'To: ' . $address, 'Subject: ' . $subject,
		'Message-ID: ' . $mid, 'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000', 'MIME-Version: 1.0',
		'Content-Type: multipart/mixed; boundary="OUT"', '',
		'--OUT', 'Content-Type: multipart/related; boundary="REL"', '',
		'--REL', 'Content-Type: multipart/alternative; boundary="ALT"', '',
		'--ALT', 'Content-Type: text/plain; charset=UTF-8', '', str_repeat($line, 3),
		'--ALT', 'Content-Type: text/html; charset=UTF-8', '',
		'<p>' . str_repeat($line, 3) . '</p><img src="cid:logo123@elsewhere.example">', '--ALT--',
		'--REL', 'Content-Type: image/png; name="logo.png"', 'Content-ID: <logo123@elsewhere.example>',
		'Content-Disposition: inline; filename="logo.png"', 'Content-Transfer-Encoding: base64', '',
		chunk_split(base64_encode($png)), '--REL--',
		'--OUT', 'Content-Type: application/pdf; name="' . $word . '-report.pdf"',
		'Content-Disposition: attachment; filename="' . $word . '-report.pdf"', 'Content-Transfer-Encoding: base64', '',
		chunk_split(base64_encode('%PDF-1.4 ' . $word . ' report')), walk_extra_parts($word, $extra) . '--OUT--', '',
	)));
}

function walk_extra_parts(string $word, int $extra): string {
	$out = '';
	for ($i = 1; $i <= $extra; $i++) {
		$out .= implode("\r\n", array('--OUT', 'Content-Type: application/pdf; name="' . $word . '-extra-' . $i . '.pdf"',
			'Content-Disposition: attachment; filename="' . $word . '-extra-' . $i . '.pdf"', 'Content-Transfer-Encoding: base64', '',
			chunk_split(base64_encode('%PDF-1.4 ' . $word . ' extra ' . $i)))) . "\r\n";
	}
	return $out;
}

/** One message with report.docx, budget.xlsx, a Word 97 .doc and a PDF attached, declared octet-stream as most senders do. */
function walk_deliver_docs(string $address, string $tag): void {
	$dir = PathHelper::getIncludePath('tests/unit/fixtures/doc_text');
	$mid = '<walk-docs-' . bin2hex(random_bytes(6)) . '@elsewhere.example>';
	$lines = array(
		'From: "Walk Sender" <sender@elsewhere.example>', 'To: ' . $address, 'Subject: Documents ' . $tag,
		'Message-ID: ' . $mid, 'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000', 'MIME-Version: 1.0',
		'Content-Type: multipart/mixed; boundary="OUT"', '',
		'--OUT', 'Content-Type: text/plain; charset=UTF-8', '', 'The ' . $tag . ' report and budget are attached.',
	);
	$files = array('report.docx' => 'Report-' . $tag . '.docx', 'budget.xlsx' => 'Budget-' . $tag . '.xlsx',
		'poi-simple-table.doc' => 'Letter-' . $tag . '.doc');
	foreach ($files as $src => $name) {
		$lines = array_merge($lines, array('--OUT', 'Content-Type: application/octet-stream; name="' . $name . '"',
			'Content-Disposition: attachment; filename="' . $name . '"', 'Content-Transfer-Encoding: base64', '',
			chunk_split(base64_encode((string)file_get_contents($dir . '/' . $src)))));
	}
	$lines = array_merge($lines, array('--OUT', 'Content-Type: application/pdf; name="Scan-' . $tag . '.pdf"',
		'Content-Disposition: attachment; filename="Scan-' . $tag . '.pdf"', 'Content-Transfer-Encoding: base64', '',
		chunk_split(base64_encode('%PDF-1.4 ' . $tag . ' scan')), '--OUT--', ''));
	(new InboundEmailRouter())->processEmail(implode("\r\n", $lines), $address);
	$q = DbConnector::get_instance()->get_db_link()->prepare('SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages WHERE iem_message_id_header = ?');
	$q->execute(array($mid));
	$id = intval($q->fetchColumn());
	echo $id > 0 ? "delivered message $id (documents $tag)\n" : "NOT delivered: documents $tag\n";
}

function walk_deliver(string $address, int $n, string $tag): void {
	$words = array('zebracorn', 'quokkafig', 'lemonade', 'pangolin', 'marmalade', 'axolotl');
	$db = DbConnector::get_instance()->get_db_link();
	for ($i = 0; $i < $n; $i++) {
		$word = $words[$i % count($words)] . $tag;
		list($mid, $raw) = walk_raw($address, ucfirst($tag) . ' message ' . ($i + 1) . ': ' . $word, $word);
		(new InboundEmailRouter())->processEmail($raw, $address);
		$q = $db->prepare('SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages WHERE iem_message_id_header = ?');
		$q->execute(array($mid));
		$id = intval($q->fetchColumn());
		echo $id > 0 ? "delivered message $id ($word)\n" : "NOT delivered: $word\n";
	}
}

/**
 * Deliver through the relay program: seal with the binary built from the tree,
 * store with the pull's ingest step. The recipient entry is the exporter's
 * answer for a relay reporting the version that seals to X-Wing keys.
 */
function walk_deliver_relay(InboundEmailDomain $domain, string $address, int $n, string $tag, int $extra = 0): void {
	// A relay-fronted Fortress mailbox seals at the relay only under the add-on.
	if (!$domain->relay_seals_to_owner()) {
		$domain->set('ied_relay_seals_to_owner', true);
		$domain->save();
		$domain = new InboundEmailDomain(intval($domain->key), TRUE);
		echo "Seal at the relay switched on for {$domain->get('ied_domain')}\n";
	}
	$alias = null;
	foreach (new MultiInboundEmailAlias(array('iea_ied_inbound_email_domain_id' => intval($domain->key), 'deleted' => false)) as $a) {
		$alias = $a;
	}
	if ($alias === null) {
		walk_fail('the fixture has no mailbox');
	}
	$relay = new MailboxRelay(NULL);
	// A relay that seals to an X-Wing key: the map leaves a 1216-byte key out for an older one.
	$relay->set('mrl_last_health_json', json_encode(array('state' => 'ok', 'provisioned' => RelayVersion::SEALS_POST_QUANTUM)));
	$exporter = (new ReflectionClass('RelayMapExporter'))->newInstanceWithoutConstructor();
	(new ReflectionProperty('RelayMapExporter', 'relay'))->setValue($exporter, $relay);
	$target = (new ReflectionMethod('RelayMapExporter', 'clientSealTarget'))->invoke($exporter, $alias, $domain);
	if ($target === null) {
		walk_fail('the mailbox takes no browser-held key: move the domain to Fortress with Seal at the relay on, '
			. 'and set up the mail vault first');
	}

	$work = sys_get_temp_dir() . '/walk-relay-' . bin2hex(random_bytes(4));
	mkdir($work . '/spool', 0700, true);
	$bin = $work . '/relay-sealer';
	$src = PathHelper::getIncludePath('plugins/mailbox/provisioning/relay-sealer');
	exec('cd ' . escapeshellarg($src) . ' && CGO_ENABLED=0 go build -o ' . escapeshellarg($bin) . ' . 2>&1', $out, $rc);
	if ($rc !== 0) {
		walk_fail('go build failed: ' . implode(' ', $out));
	}
	file_put_contents($work . '/routing.json', json_encode(array(
		'version' => 1, 'tenants' => array('walk' => (object)array()),
		'recipients' => array(strtolower($address) => array('public_key' => $target[0], 'key_kind' => 'client',
			'key_scope' => InboundEmailMessage::SEAL_SCOPE_FORTRESS, 'key_generation' => $target[1],
			'mode' => 'store', 'tenant' => 'walk')),
		'domains' => (object)array(),
	)));

	$consumer = new RelaySpoolConsumer(new MailboxRelay(NULL));
	$ingest = new ReflectionMethod(RelaySpoolConsumer::class, 'ingestOne');
	$words = array('zebracorn', 'quokkafig', 'lemonade', 'pangolin', 'marmalade', 'axolotl');
	$db = DbConnector::get_instance()->get_db_link();
	try {
		for ($i = 0; $i < $n; $i++) {
			$word = $words[$i % count($words)] . $tag;
			list($mid, $raw) = walk_raw($address, 'Relay message ' . ($i + 1) . ': ' . $word, $word, $extra);
			$proc = proc_open(array($bin, $address, 'sender@elsewhere.example'), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
				$pipes, null, array('JOINERY_RELAY_ROUTING' => $work . '/routing.json', 'JOINERY_RELAY_SPOOL' => $work . '/spool'));
			fwrite($pipes[0], $raw);
			fclose($pipes[0]);
			$err = stream_get_contents($pipes[2]);
			fclose($pipes[1]);
			fclose($pipes[2]);
			if (proc_close($proc) !== 0) {
				walk_fail('the relay program refused the message: ' . trim($err));
			}
			foreach ((array)glob($work . '/spool/*.meta') as $meta) {
				$spool_id = basename($meta, '.meta');
				$outcome = (string)$ingest->invoke($consumer, $work . '/spool/' . $spool_id . '.seal', $meta, $spool_id);
				@unlink($meta);
				@unlink($work . '/spool/' . $spool_id . '.seal');
				$q = $db->prepare('SELECT iem_inbound_email_message_id FROM iem_inbound_email_messages WHERE iem_relay_spool_id = ?');
				$q->execute(array($spool_id));
				echo "relay-sealed message " . intval($q->fetchColumn()) . " ($word): $outcome\n";
			}
		}
	} finally {
		foreach (array_merge((array)glob($work . '/spool/*'), array($bin, $work . '/routing.json')) as $f) {
			@unlink($f);
		}
		@rmdir($work . '/spool');
		@rmdir($work);
	}
}

/**
 * A Fortress fixture without a browser: a `mail` vault from a keypair minted
 * here, the domain at Fortress, and the secret and a fresh password in the
 * purpose's 0600 key file.
 */
function walk_make_fortress(User $user, InboundEmailDomain $domain, string $purpose): void {
	$box = new SealedBox();
	$pair = $box->generateKeypair();
	$pub = base64_encode(SealedBox::b64url_decode($pair['public']));
	$db = DbConnector::get_instance()->get_db_link();
	$db->prepare("INSERT INTO uev_user_encryption_vaults (uev_usr_user_id, uev_scope, uev_custody, uev_public_key, uev_salt, uev_key_generation)
		VALUES (?, ?, 'client', ?, ?, 1)")->execute(array(intval($user->key), InboundEmailMessage::SEAL_SCOPE_FORTRESS, $pub,
		base64_encode(random_bytes(16))));
	InboundEmailMessage::forgetSealScopes();
	$domain->set_security_level(InboundEmailDomain::LEVEL_FORTRESS);
	$domain->save();
	$password = bin2hex(random_bytes(16));
	$user->set('usr_password', User::GeneratePassword($password));
	// Whoever holds a vault owes a second factor (AccountHold), so the app would
	// open on that page. An authenticator nobody reads settles it, and this
	// cadence asks for no code at the app's sign-in.
	$user->set('usr_2fa_cadence', 'sensitive_only');
	$user->save();
	$base32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
	$user->enable_totp(implode('', array_map(function () use ($base32) { return $base32[random_int(0, 31)]; }, range(1, 32))));
	$file = sprintf(APP_KEYFILE, $purpose);
	$old = umask(077);
	file_put_contents($file, json_encode(array('user_id' => intval($user->key), 'email' => (string)$user->get('usr_email'),
		'password' => $password, 'mail_secret' => $pair['secret'], 'mail_public' => $pub)));
	umask($old);
	chmod($file, 0600);
	echo "mail vault made, domain at Fortress; key file $file\n";
}

/**
 * Approve a signed-in app's enrollment the way the link page does: the mail
 * secret (the vault's 32-byte X-Wing seed, as the browser's keyring hands it
 * over) sealed to the device key, then the approval as the fixture user.
 */
function walk_approve_device(array $names, string $purpose, string $code): void {
	$file = sprintf(APP_KEYFILE, $purpose);
	$keys = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
	if (!is_array($keys)) {
		walk_fail('no key file for ' . $purpose . ': create it with --fortress');
	}
	$link = DeviceLink::load_open_by_code($code);
	if (!$link || !$link->is_bound() || intval($link->get('dlk_usr_user_id')) !== intval($keys['user_id'])) {
		walk_fail('no open enrollment of this fixture\'s app under that code');
	}
	$secret = SealedBox::b64url_decode($keys['mail_secret']);
	$blob = (new SealedBox())->sealEdge($secret, (string)$link->get('dlk_device_pubkey'));
	require_once(PathHelper::getIncludePath('logic/drive_device_link_approve_logic.php'));
	$session = SessionControl::get_instance();
	$session->set_api_user(intval($keys['user_id']));
	try {
		// The link page asks a member with a second factor to confirm it first.
		if (session_id() === '') {
			session_id(bin2hex(random_bytes(16)));
		}
		$session->stamp_second_factor();
		$result = drive_device_link_approve_logic(array('code' => $code,
			'sealed_vault_keys' => array(InboundEmailMessage::SEAL_SCOPE_FORTRESS => $blob)));
	} finally {
		$session->clear_api_user();
	}
	if ($result->error) {
		walk_fail('approval refused: ' . $result->error);
	}
	echo 'approved device ' . intval($result->data['device_id']) . ' (' . $result->data['device_name'] . ")\n";
}

/** The fixture's mailbox, or a refusal. */
function walk_alias(array $names): InboundEmailAlias {
	$domain = walk_domain($names['domain']);
	if ($domain) {
		foreach (new MultiInboundEmailAlias(array('iea_ied_inbound_email_domain_id' => intval($domain->key), 'deleted' => false)) as $a) {
			return new InboundEmailAlias(intval($a->key), TRUE);
		}
	}
	walk_fail('no fixture mailbox; create it first');
}

function walk_add_rule(array $names, string $word, string $forward): void {
	$alias = walk_alias($names);
	$user = walk_user($names['email']);
	$f = new InboundEmailFilter(NULL);
	$f->set('ief_iea_inbound_email_alias_id', intval($alias->key));
	$f->set('ief_ied_inbound_email_domain_id', intval($alias->get('iea_ied_inbound_email_domain_id')));
	$f->set('ief_name', 'walk rule ' . $word);
	$f->set('ief_is_enabled', true);
	$f->set('ief_match_subject', $word);
	if ($forward !== '') {
		$f->set('ief_action_forward_to', $forward);
	} else {
		$f->set('ief_action_star', true);
	}
	$f->prepare();
	$f->save();
	if ($forward !== '') {
		$f = new InboundEmailFilter(intval($f->key), TRUE);
		$f->recordForwardAcknowledgment(intval($user->key));
		$f->save();
		// The destination's owner agreed, as following the confirmation link
		// does (ForwardConfirmation::confirm()): a forward goes only to a
		// confirmed destination, and nobody reads an .invalid inbox.
		$domain_id = intval($alias->get('iea_ied_inbound_email_domain_id'));
		$dest = InboundForwardDestination::find($domain_id, intval($alias->key), $forward);
		if (!$dest) {
			$dest = new InboundForwardDestination(NULL);
			$dest->set('ifd_ied_inbound_email_domain_id', $domain_id);
			$dest->set('ifd_iea_inbound_email_alias_id', intval($alias->key));
			$dest->set('ifd_destination', strtolower(trim($forward)));
		}
		if (!$dest->is_confirmed()) {
			$dest->set('ifd_status', InboundForwardDestination::STATUS_CONFIRMED);
			$dest->set('ifd_confirmed_time', gmdate('Y-m-d H:i:s'));
			$dest->save();
		}
	}
	echo 'rule ' . intval($f->key) . ': subject contains "' . $word . '" → ' . ($forward !== '' ? 'forward to ' . $forward : 'star') . "\n";
}

function walk_retire_key(array $names, string $purpose): void {
	$file = sprintf(APP_KEYFILE, $purpose);
	$keys = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
	if (!is_array($keys)) {
		walk_fail('no key file for ' . $purpose . ': create it with --fortress');
	}
	$pair = (new SealedBox())->generateKeypair();
	$pub = base64_encode(SealedBox::b64url_decode($pair['public']));
	DbConnector::get_instance()->get_db_link()->prepare("UPDATE uev_user_encryption_vaults
		SET uev_public_key = ?, uev_key_generation = uev_key_generation + 1
		WHERE uev_usr_user_id = ? AND uev_scope = ?")
		->execute(array($pub, intval($keys['user_id']), InboundEmailMessage::SEAL_SCOPE_FORTRESS));
	(new ReflectionMethod('VaultClientRotation', 'forgetScopeOnDevices'))->invoke(null, intval($keys['user_id']),
		InboundEmailMessage::SEAL_SCOPE_FORTRESS);
	InboundEmailMessage::forgetSealScopes();
	$keys['mail_secret'] = $pair['secret'];
	$keys['mail_public'] = $pub;
	$old = umask(077);
	file_put_contents($file, json_encode($keys));
	umask($old);
	echo "mail key retired: a new one is in $file; every device was told it no longer holds mail\n";
}

function walk_ai_on(array $names, string $origin): void {
	$alias = walk_alias($names);
	$domain = walk_domain($names['domain']);
	$user = walk_user($names['email']);
	$domain->set('ied_ai_processing_enabled', true);
	$domain->save();
	MailboxAliasConfig::clearPostureCache();
	MailboxDeviceAiHost::setForUser(intval($user->key), MailboxDeviceAiHost::normalizeOrigin($origin));
	$address = 'box@' . $names['domain'];
	foreach (array('email_triage', 'email_security_scan') as $job) {
		$recipe = new Recipe(NULL);
		$recipe->set('rcp_name', 'walk ' . $job);
		$recipe->set('rcp_mode', Recipe::MODE_PIPELINE);
		$recipe->set('rcp_pipeline_job', $job);
		$recipe->set('rcp_source_config', json_encode(array('mailbox_aliases' => array($address))));
		$recipe->set('rcp_owner_user_id', intval($user->key));
		$recipe->set('rcp_enabled', true);
		$recipe->save();
		echo "recipe " . intval($recipe->key) . " ($job) on $address\n";
	}
	echo "AI on for {$names['domain']}, model origin " . MailboxDeviceAiHost::originForUser(intval($user->key)) . "\n";
}

/** Remove the purpose's fixture: the domain (its mailbox, grants and messages with it), then the user. */
function walk_retire(array $names): void {
	$domain = walk_domain($names['domain']);
	if ($domain) {
		$domain->permanent_delete();
		echo "retired domain {$names['domain']}\n";
	}
	$user = walk_user($names['email']);
	if ($user) {
		$id = intval($user->key);
		$db = DbConnector::get_instance()->get_db_link();
		$db->prepare('DELETE FROM aip_recipe_item_log WHERE aip_rcp_recipe_id IN (SELECT rcp_recipe_id FROM rcp_recipes WHERE rcp_owner_user_id = ?)')
			->execute(array($id));
		$db->prepare('DELETE FROM rcp_recipes WHERE rcp_owner_user_id = ?')->execute(array($id));
		$user->permanent_delete();
		echo "retired user $id\n";
	}
}

/** Retire every claude-walk fixture made more than PRUNE_DAYS ago (its user's birth stamp). */
function walk_prune(): void {
	$q = DbConnector::get_instance()->get_db_link()->prepare("SELECT usr_email FROM usr_users
		WHERE usr_email LIKE 'claude-walk-%@example.com' AND usr_terms_accepted_time < ?");
	$q->execute(array(gmdate('Y-m-d H:i:s', time() - PRUNE_DAYS * 86400)));
	foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $email) {
		if (preg_match('/^claude-walk-([a-z0-9-]+)@example\.com$/', $email, $m)) {
			try {
				walk_retire(walk_names($m[1]));
			} catch (\Throwable $e) {
				fwrite(STDERR, 'walk_fixture: could not prune ' . $email . ': ' . $e->getMessage() . "\n");
			}
		}
	}
}

function walk_expire_handoff(): void {
	if (is_file(WALK_HANDOFF) && filemtime(WALK_HANDOFF) < time() - WALK_HANDOFF_MAX_AGE) {
		@unlink(WALK_HANDOFF);
	}
}

function walk_write_handoff(User $user): void {
	$password = bin2hex(random_bytes(16));
	$user->set('usr_password', User::GeneratePassword($password));
	$user->save();
	if (!is_dir(dirname(WALK_HANDOFF))) {
		@mkdir(dirname(WALK_HANDOFF), 0700, true);
	}
	$old = umask(077);
	// The site the account was made on: walk_vault.js signs in there, not at
	// a fixed address.
	$host = preg_replace('#^https?://#', '', (string)Globalvars::get_instance()->get_setting('webDir'));
	$host = rtrim((string)$host, '/');
	file_put_contents(WALK_HANDOFF, json_encode(array('user_id' => intval($user->key),
		'email' => (string)$user->get('usr_email'), 'password' => $password,
		'base' => $host !== '' ? 'https://' . $host : '')));
	umask($old);
	chmod(WALK_HANDOFF, 0600);
}

// ------------------------------------------------------------------ main

if (!Globalvars::get_instance()->get_setting('debug')) {
	walk_fail('refused: the debug setting is off (this is not a dev site)');
}
walk_expire_handoff();

$args = array_values(array_filter(array_slice($argv, 1), function ($a) { return strpos($a, '--') !== 0; }));
$opts = array();
foreach (array_slice($argv, 1) as $a) {
	if (preg_match('/^--([a-z]+)=(.*)$/', $a, $m)) {
		$opts[$m[1]] = $m[2];
	} elseif (preg_match('/^--([a-z]+)$/', $a, $m)) {
		$opts[$m[1]] = true;
	}
}
$command = $args[0] ?? '';
if ($command === '' || !isset($args[1])) {
	walk_fail('usage: create|deliver|deliver-relay|approve-device|add-rule|retire-key|ai-on|retire|status <purpose> ... (see the file header)');
}
$names = walk_names($args[1]);
$address = 'box@' . $names['domain'];

switch ($command) {
	case 'create':
		walk_prune();
		walk_retire($names);
		$user = new User(NULL);
		$user->set('usr_first_name', 'Claude');
		$user->set('usr_last_name', 'Walk ' . $args[1]);
		$user->set('usr_email', $names['email']);
		$user->set('usr_password', User::GeneratePassword(bin2hex(random_bytes(24))));
		$user->set('usr_permission', intval($opts['permission'] ?? 5));
		$user->set('usr_terms_accepted_time', gmdate('Y-m-d H:i:s'));
		$user->set('usr_is_activated', true);
		// Past the setup wizard: dismissed AND every step seen, or each page
		// view sends the walk to /setup.
		SetupSteps::markPastOnboarding($user);
		$user->save();
		$user->load();
		$uid = intval($user->key);

		$domain = new InboundEmailDomain(NULL);
		$domain->set('ied_domain', $names['domain']);
		$domain->set('ied_is_enabled', true);
		$domain->set('ied_owner_usr_user_id', $uid);
		$domain->save();
		$domain = new InboundEmailDomain(intval($domain->key), TRUE);
		$domain->set_security_level(InboundEmailDomain::LEVEL_STANDARD);
		$domain->save();

		$alias = new InboundEmailAlias(NULL);
		$alias->set('iea_ied_inbound_email_domain_id', intval($domain->key));
		$alias->set('iea_alias', 'box');
		$alias->set('iea_delivery_mode', InboundEmailAlias::MODE_STORE);
		$alias->set('iea_destinations', '');
		$alias->set('iea_is_enabled', true);
		$alias->save();
		InboundEmailMailboxGrant::sync_for_alias(intval($alias->key), array($uid));

		echo "user $uid ({$names['email']}), domain " . intval($domain->key) . " ({$names['domain']}), mailbox "
			. intval($alias->key) . " ($address)\n";
		if (array_key_exists('fortress', $opts)) {
			walk_make_fortress(new User($uid, TRUE), $domain, $args[1]);
			walk_deliver($address, max(0, intval($opts['messages'] ?? 2)), 'fortress');
			break;
		}
		@unlink(sprintf(APP_KEYFILE, $args[1]));
		walk_deliver($address, max(0, intval($opts['messages'] ?? 2)), 'standard');
		walk_write_handoff(new User($uid, TRUE));
		copy(__DIR__ . '/walk_vault.js', WALK_SCRIPT);
		echo "handoff written: " . WALK_HANDOFF . " (delete it after the browser step)\n";
		echo "browser step: browser_run_code_unsafe with filename " . WALK_SCRIPT . "\n";
		break;

	case 'deliver':
		if (!walk_domain($names['domain'])) {
			walk_fail('no fixture for ' . $args[1] . '; create it first');
		}
		walk_deliver($address, max(1, intval($args[2] ?? 1)), preg_replace('/[^a-z0-9]/', '', strtolower((string)($args[3] ?? 'more'))) ?: 'more');
		break;

	case 'deliver-docs':
		if (!walk_domain($names['domain'])) {
			walk_fail('no fixture for ' . $args[1] . '; create it first');
		}
		walk_deliver_docs($address, preg_replace('/[^a-z0-9]/', '', strtolower((string)($args[2] ?? 'docs'))) ?: 'docs');
		break;

	case 'deliver-relay':
		$domain = walk_domain($names['domain']);
		if (!$domain) {
			walk_fail('no fixture for ' . $args[1] . '; create it first');
		}
		walk_deliver_relay($domain, $address, max(1, intval($args[2] ?? 1)), preg_replace('/[^a-z0-9]/', '', strtolower((string)($args[3] ?? 'relay'))) ?: 'relay',
			max(0, min(200, intval($opts['parts'] ?? 0))));
		break;

	case 'add-rule':
		walk_add_rule($names, (string)($args[2] ?? 'invoice'), (string)($opts['forward'] ?? ''));
		break;

	case 'retire-key':
		walk_retire_key($names, $args[1]);
		break;

	case 'ai-on':
		walk_ai_on($names, (string)($args[2] ?? ''));
		break;

	case 'approve-device':
		walk_approve_device($names, $args[1], (string)($args[2] ?? ''));
		break;

	case 'retire':
		walk_retire($names);
		@unlink(sprintf(APP_KEYFILE, $args[1]));
		break;

	case 'status':
		$user = walk_user($names['email']);
		$domain = walk_domain($names['domain']);
		if (!$user && !$domain) {
			echo "no fixture for {$args[1]}\n";
			break;
		}
		echo 'user ' . ($user ? intval($user->key) : '-') . ', domain ' . ($domain ? intval($domain->key) . ' at ' . $domain->security_level() : '-') . "\n";
		if ($domain) {
			$db = DbConnector::get_instance()->get_db_link();
			$q = $db->prepare("SELECT m.iem_inbound_email_message_id AS id, SUBSTRING(COALESCE(m.iem_sealed_key, '(plain)') FROM 1 FOR 18) AS key_frame,
					(SELECT STRING_AGG(COALESCE(NULLIF(a.ima_filename, ''), '(nameless)'), ', ' ORDER BY a.ima_inbound_message_attachment_id)
					   FROM ima_inbound_message_attachments a WHERE a.ima_iem_inbound_email_message_id = m.iem_inbound_email_message_id) AS parts
				FROM iem_inbound_email_messages m WHERE m.iem_ied_inbound_email_domain_id = ? ORDER BY 1");
			$q->execute(array(intval($domain->key)));
			foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
				echo "  message {$r['id']}: {$r['key_frame']}  parts: " . ($r['parts'] ?? '') . "\n";
			}
		}
		break;

	default:
		walk_fail('unknown command ' . $command);
}
exit(0);
