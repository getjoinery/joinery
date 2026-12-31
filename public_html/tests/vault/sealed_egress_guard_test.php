<?php
/** @joinery-test
 * name: sealed_egress_guard
 * tier: db
 * env: dev-only
 * needs: []
 */
/**
 * The hot-turn rule (specs/implemented/sealed_content_egress.md § Layer 2).
 *
 * The rule in one sentence: once a process has actually opened sealed content,
 * any long string it writes to the database must land somewhere that protects
 * it. Everything below is a consequence of that sentence, and each check exists
 * because getting it wrong is a silent confidentiality failure rather than a
 * visible bug.
 *
 * What is pinned here:
 *
 *  - a cold process is unaffected, which is the cost argument: nearly every
 *    request in the platform is cold and pays one boolean check;
 *  - fetching a vault key is not the same as reading content, so enrolment and
 *    rotation do not arm the rule;
 *  - once armed, a long plaintext write into a table with no sealing throws,
 *    and the exception names the destination — the message IS the fix
 *    instruction, so its content is asserted, not just its type;
 *  - the two ways a write passes while hot: the value is already sealed, or the
 *    row it lands in is sealed to the same owner;
 *  - the threshold is a deliberate, tested boundary rather than a number
 *    someone can drift;
 *  - mail is refused outright unless the call site names why it is allowed;
 *  - a unit-of-work boundary scopes the rule without laundering it — an outer
 *    hot state survives, so nesting cannot be used to go cold;
 *  - an owner-approved action writes exactly what was approved, and only for
 *    that owner; a declared content-free site writes metadata; both have a
 *    fixed, enumerated set of callers.
 *
 * Run: php tests/run.php db --filter=sealed_egress_guard
 *
 * @version 1.6 - DirectCapability's DNS cache is a declared content-free writer
 * @version 1.5 - MailboxReadAudit is a declared content-free writer (mail_access_hardening WP1)
 * @version 1.4 - window store is RamStore: no APCu probe, a CLI process holds windows as the web does
 * @version 1.3 - v2 (X-Wing) seal and edge-seal prefixes count as sealed
 * @version 1.2 - consentToValues() and contentFree()
 * @version 1.1 - integer id lists pass at any length
 * @version 1.0
 */

require_once(__DIR__ . '/../lib/harness.php');
require_once(__DIR__ . '/../lib/tree_walk.php');
harness_boot();
require_once(__DIR__ . '/../lib/vault_fixtures.php');
require_once(PathHelper::getIncludePath('includes/SealedEgressGuard.php'));
require_once(PathHelper::getIncludePath('includes/VaultCrypto.php'));
require_once(PathHelper::getIncludePath('includes/VaultUnlock.php'));
require_once(PathHelper::getIncludePath('includes/EmailSender.php'));
require_once(PathHelper::getIncludePath('includes/EmailMessage.php'));
require_once(PathHelper::getIncludePath('data/api_idempotency_keys_class.php'));

if (!vault_ensure_session()) {
	harness_skip('could not start a CLI session');
	harness_finish();
}

/** A string comfortably over the threshold — the shape of a subject or a summary. */
function seg_long(string $seed = 'x'): string {
	return str_repeat($seed, SealedEgressGuard::THRESHOLD + 20);
}

/** Run $fn and return the SealedContentEgressException it threw, or null. */
function seg_refusal(callable $fn): ?SealedContentEgressException {
	try {
		$fn();
	} catch (SealedContentEgressException $e) {
		return $e;
	}
	return null;
}

try {
	$db = DbConnector::get_instance()->get_db_link();

	// =====================================================================
	section('a cold process is untouched');

	SealedEgressGuard::reset();
	check(!SealedEgressGuard::isHot(), 'a fresh process is cold');

	// err_general_errors has no sealing of any kind, so this is the write the
	// rule would refuse if it were armed. Cold, it is nobody's business.
	$cold_row = new GeneralError(NULL);
	$cold_row->set('err_level', 'Test');
	$cold_row->set('err_message', seg_long('c'));
	$cold_row->save();
	harness_register_row('err_general_errors', 'err_general_error_id', (int)$cold_row->key);
	check((int)$cold_row->key > 0, 'a long plaintext write to an unsealable table succeeds while cold');

	// =====================================================================
	section('holding a key is not the same as reading content');

	$fixture = vault_fixture_vault('SealEgress');
	$owner_id = (int)$fixture['user']->key;
	$vault = $fixture['vault'];

	SealedEgressGuard::reset();
	SealedEgressGuard::noteScopeOpened($owner_id);
	check(!SealedEgressGuard::isHot(),
		'noting an opened scope does not arm the rule — enrolment and rotation fetch keys without reading');
	check(SealedEgressGuard::ownerUserId() === $owner_id,
		'but the owner is recorded, ready to attribute a read that follows');

	// =====================================================================
	section('opening sealed content arms it');

	$crypto = new VaultCrypto();
	$dek = $crypto->newItemDek();
	$blob = $crypto->sealField('a decrypted subject line', $dek, 'test:1:subject');
	$opened = $crypto->openField($blob, $dek, 'test:1:subject');
	check($opened === 'a decrypted subject line', 'the content opens normally');
	check(SealedEgressGuard::isHot(), 'and opening it is what makes the process hot');
	check(in_array('test:1:subject', SealedEgressGuard::sources(), true),
		'the source is recorded, so a refusal can say what was read');

	// =====================================================================
	section('while hot, a long plaintext write is refused');

	$refusal = seg_refusal(function () {
		$hot_row = new GeneralError(NULL);
		$hot_row->set('err_level', 'Test');
		$hot_row->set('err_message', seg_long('h'));
		$hot_row->save();
	});
	check($refusal !== null, 'the write throws SealedContentEgressException');
	check($refusal && strpos($refusal->getMessage(), 'err_general_errors') !== false,
		'the message names the destination table');
	check($refusal && strpos($refusal->getMessage(), 'test:1:subject') !== false,
		'and names the source scope that made the process hot');
	check($refusal && strpos($refusal->getMessage(), 'reference') !== false,
		'and states the preferred fix, because the exception is the instruction');

	// =====================================================================
	section('the threshold is a boundary, not a suggestion');

	$at_threshold = str_repeat('t', SealedEgressGuard::THRESHOLD);
	$short_row = new GeneralError(NULL);
	$short_row->set('err_level', 'Test');
	$short_row->set('err_message', $at_threshold);
	$short_row->save();
	harness_register_row('err_general_errors', 'err_general_error_id', (int)$short_row->key);
	check((int)$short_row->key > 0,
		'a value exactly at the threshold passes while hot — the accepted residual gap of decision 8');

	$over = seg_refusal(function () {
		$row = new GeneralError(NULL);
		$row->set('err_level', 'Test');
		$row->set('err_message', str_repeat('t', SealedEgressGuard::THRESHOLD + 1));
		$row->save();
	});
	check($over !== null, 'one character over the threshold is refused');

	// =====================================================================
	section('already-sealed values pass');

	$idem = new ApiIdempotencyKey(NULL);
	$idem->set('aik_key_hash', hash('sha256', 'seg-' . $owner_id));
	$idem->set('aik_credential_scope', 'user:' . $owner_id);
	$idem->set('aik_action', 'seg/test');
	$idem->set('aik_body_hash', hash('sha256', 'body'));
	$idem->save();
	harness_register_row('aik_api_idempotency_keys', 'aik_api_idempotency_key_id', (int)$idem->key);
	check((int)$idem->key > 0, 'a row with no long values inserts while hot');

	$response = json_encode(array('subject' => seg_long('r')));
	ApiIdempotencyKey::sealColumns((int)$idem->key, $vault, array('aik_response_body' => $response));
	$stored = $db->prepare('SELECT aik_response_body, aik_content_sealed, aik_sealed_owner_user_id
		FROM aik_api_idempotency_keys WHERE aik_api_idempotency_key_id = ?');
	$stored->execute(array((int)$idem->key));
	$idem_row = $stored->fetch(PDO::FETCH_ASSOC);
	check(strpos((string)$idem_row['aik_response_body'], 'v1.aead.') === 0,
		'sealColumns() writes ciphertext through the guard while hot — this is how the fix passes the rule');
	check(strpos((string)$response, (string)$idem_row['aik_response_body']) === false,
		'and no plaintext of the response survives in the column');

	// The cache's contract when it cannot be read: the response is gone, the row
	// is not. Suppressing the duplicate is the part that protects the client, and
	// it survives a locked vault (specs/implemented/sealed_content_egress.md § decision 6).
	$locked_read = false;
	try {
		(new ApiIdempotencyKey((int)$idem->key, TRUE))->get('aik_response_body');
	} catch (VaultLockedException $e) {
		$locked_read = true;
	}
	check($locked_read, 'a sealed cached body reads as locked, not as ciphertext');
	$survives = $db->prepare('SELECT aik_key_hash FROM aik_api_idempotency_keys
		WHERE aik_api_idempotency_key_id = ?');
	$survives->execute(array((int)$idem->key));
	check((string)$survives->fetchColumn() === hash('sha256', 'seg-' . $owner_id),
		'while the key row itself stands, so a retry is still refused rather than re-executed');

	// A seal flag arrives as a real bool, as t/f, as 0/1, or as whatever string a
	// field spec declared. All but a bare false are truthy in PHP, and a row
	// wrongly read as sealed has its content columns skipped by save() and
	// silently never written — which is exactly what a plain unsealed row looked
	// like before this was pinned.
	$unsealed = new ApiIdempotencyKey((int)$idem->key, TRUE);
	check($unsealed->rowIsSealed(), 'a genuinely sealed row reports sealed');
	$plain = new ApiIdempotencyKey(NULL);
	check(!$plain->rowIsSealed(), 'and a row with no flag set reports unsealed, whatever spelling the default uses');

	// The browser's format is sealed too: a Fortress row's fields and its
	// edge-sealed DEK, written by a hot process (a raise to end-to-end).
	check(SealedEgressGuard::isSealedBlob('v1.edge.' . base64_encode(random_bytes(80)))
		&& SealedEgressGuard::isSealedBlob('v2.edgeseal.mail.' . base64_encode(random_bytes(80)))
		&& SealedEgressGuard::isSealedBlob('v2.seal.' . base64_encode(random_bytes(80))),
		'browser-format content and keys count as sealed');
	check(!SealedEgressGuard::isSealedBlob('v1.edgy plaintext ' . seg_long('e')),
		'and a near-miss prefix does not');

	// =====================================================================
	section('a list of integer ids is a reference, not content');

	// The mailbox search index queues message ids for re-indexing as a JSON
	// array on its bookkeeping row; past eight or so ids the array is longer
	// than THRESHOLD, and the process that writes it is hot because it just
	// decrypted those messages to index them. On a production mailbox that
	// refusal took every search down with a 422. Digits carry no content.
	$id_list = json_encode(range(100000, 100020));
	check(strlen($id_list) > SealedEgressGuard::THRESHOLD, 'the id list under test is over the threshold');
	check(SealedEgressGuard::isIntegerList($id_list), 'a JSON array of integers is recognised as a list');
	check(SealedEgressGuard::isIntegerList('5, 2110, 101623, 101621, 101619, 101617, 101616, 101614, 101613, 101612'),
		'so is a bare comma-separated list');
	check(!SealedEgressGuard::isIntegerList('["' . seg_long('x') . '"]'), 'a JSON array holding a string is not');
	check(!SealedEgressGuard::isIntegerList('[1,2,3] ' . seg_long('y')), 'nor is a list with text after it');
	check(!SealedEgressGuard::isIntegerList(''), 'nor an empty string');

	$list_row = new GeneralError(NULL);
	$list_row->set('err_level', 'Test');
	$list_row->set('err_message', $id_list);
	$list_row->save();
	harness_register_row('err_general_errors', 'err_general_error_id', (int)$list_row->key);
	check((int)$list_row->key > 0, 'a long integer list writes to an unsealed table while hot');

	$text_in_list = seg_refusal(function () use ($id_list) {
		$row = new GeneralError(NULL);
		$row->set('err_level', 'Test');
		$row->set('err_message', $id_list . ' ' . seg_long('z'));
		$row->save();
	});
	check($text_in_list !== null, 'but the same list with text appended is still refused');

	// =====================================================================
	section('a row sealed to the recorded owner may receive plaintext');

	// The row above is now sealed to this owner. Writing a long value into a
	// column it does NOT seal is still landing in a protected row, so it passes:
	// the rule is about where content ends up, not which column names it.
	$passthrough = seg_refusal(function () use ($db, $idem) {
		$stmt = $db->prepare('UPDATE aik_api_idempotency_keys SET aik_action = ?
			WHERE aik_api_idempotency_key_id = ?');
		$stmt->execute(array(substr(seg_long('a'), 0, 120), (int)$idem->key));
	});
	check($passthrough === null, 'an update to a row sealed to the recorded owner passes while hot');

	// A save reads back the columns it did not write in the same statement.
	// Naming columns to return sends nothing anywhere.
	$returning = seg_refusal(function () use ($db, $idem) {
		$stmt = $db->prepare('UPDATE aik_api_idempotency_keys SET aik_action = ?
			WHERE aik_api_idempotency_key_id = ? RETURNING aik_response_status, aik_create_time');
		$stmt->execute(array(substr(seg_long('a'), 0, 120), (int)$idem->key));
	});
	check($returning === null, 'so does the same update returning plain columns');
	$returning_expr = seg_refusal(function () use ($db, $idem) {
		$stmt = $db->prepare('UPDATE aik_api_idempotency_keys SET aik_action = ?
			WHERE aik_api_idempotency_key_id = ? RETURNING (SELECT 1)');
		$stmt->execute(array(substr(seg_long('a'), 0, 120), (int)$idem->key));
	});
	check($returning_expr !== null, 'but one returning anything other than column names is still refused');

	// =====================================================================
	section('mail is refused unless the call site says why it is allowed');

	$mail_refusal = seg_refusal(function () {
		SealedEgressGuard::assertSendAllowed('', 'Re: your invoice');
	});
	check($mail_refusal !== null, 'a hot send with no assertion is refused');
	check($mail_refusal && strpos($mail_refusal->getMessage(), 'unencrypted channel') !== false,
		'and says why: mail is an unencrypted channel');

	$named = seg_refusal(function () {
		SealedEgressGuard::assertSendAllowed(EmailSender::EGRESS_CONTENT_FREE, 'Run finished');
	});
	check($named === null, 'a send the call site declares content-free proceeds');

	$compose = seg_refusal(function () {
		SealedEgressGuard::assertSendAllowed(EmailSender::EGRESS_USER_COMPOSE, 'my own message');
	});
	check($compose === null, 'and so does a message the user is sending themselves');

	$bogus = seg_refusal(function () {
		SealedEgressGuard::assertSendAllowed('yes', 'Re: your invoice');
	});
	check($bogus !== null,
		'an assertion that is not one of the declared ones is no assertion — a typo cannot open the door');
	foreach (array(EmailSender::EGRESS_CONTENT_FREE, EmailSender::EGRESS_USER_COMPOSE,
			EmailSender::EGRESS_ACKNOWLEDGED_FORWARD) as $constant) {
		check(in_array($constant, SealedEgressGuard::SEND_ASSERTIONS, true),
			'the guard recognises EmailSender::' . $constant, $constant);
	}

	// A refused send never reaches the transport, so it is never queued for
	// retry — which is how the equ_queued_emails spill closes without a second
	// rule anywhere near the queue.
	$before_queue = (int)$db->query('SELECT count(*) FROM equ_queued_emails')->fetchColumn();
	$send_refusal = seg_refusal(function () {
		(new EmailSender())->send(EmailMessage::create('nobody@example.com', 'Hot subject', seg_long('q')));
	});
	$after_queue = (int)$db->query('SELECT count(*) FROM equ_queued_emails')->fetchColumn();
	check($send_refusal !== null, 'EmailSender::send() refuses a hot send with no assertion');
	check($before_queue === $after_queue,
		'and nothing is queued for retry, because a message that is never sent is never queued');

	// =====================================================================
	section('a unit of work scopes the rule without laundering it');

	check(SealedEgressGuard::isHot(), 'the process is still hot going in');
	$inside = SealedEgressGuard::isolate(function () {
		$row = new GeneralError(NULL);
		$row->set('err_level', 'Test');
		$row->set('err_message', seg_long('u'));
		$row->save();
		harness_register_row('err_general_errors', 'err_general_error_id', (int)$row->key);
		return array('hot' => SealedEgressGuard::isHot(), 'id' => (int)$row->key);
	});
	check($inside['hot'] === false, 'an isolated unit starts cold');
	check($inside['id'] > 0, 'so a write of its own making succeeds');
	check(SealedEgressGuard::isHot(), 'and the outer hot state survives — nesting cannot launder a process cold');

	$still_refused = seg_refusal(function () {
		$row = new GeneralError(NULL);
		$row->set('err_level', 'Test');
		$row->set('err_message', seg_long('z'));
		$row->save();
	});
	check($still_refused !== null, 'the very next write outside the unit is refused again');

	// =====================================================================
	section('an owner-approved action may write the values they approved');

	// The approve step of the AI action queue: the owner saw these literal
	// arguments and said yes, so the action may write them in the clear —
	// and nothing else long.
	SealedEgressGuard::reset();
	SealedEgressGuard::noteScopeOpened($owner_id);
	SealedEgressGuard::markHot('aqa:1:aqa_arguments');
	$approved_notes = '  ' . seg_long('n') . '  ';
	SealedEgressGuard::consentToValues(['title' => 'short', 'notes' => $approved_notes,
		'nested' => ['deep' => seg_long('d')]], $owner_id, 'aqa:1');
	$write = function (string $message) {
		return seg_refusal(function () use ($message) {
			$row = new GeneralError(NULL);
			$row->set('err_level', 'Test');
			$row->set('err_message', $message);
			$row->save();
			harness_register_row('err_general_errors', 'err_general_error_id', (int)$row->key);
		});
	};
	check($write($approved_notes) === null, 'the exact approved value is written');
	check($write(trim($approved_notes)) === null,
		'as is a piece of it — the destination trims and caps what it stores');
	check($write(seg_long('d')) === null, 'nested argument values are covered too');
	check($write('Result: ' . trim($approved_notes)) !== null,
		'a value that merely contains an approved one is still refused');
	check($write(seg_long('q')) !== null, 'and so is anything the owner never saw');

	SealedEgressGuard::noteScopeOpened($owner_id + 1);
	check($write(trim($approved_notes)) !== null,
		'once a second person\'s content is open, one owner\'s consent covers nothing');

	SealedEgressGuard::reset();
	SealedEgressGuard::noteScopeOpened($owner_id + 1);
	SealedEgressGuard::markHot('aqa:2:aqa_arguments');
	SealedEgressGuard::consentToValues(['notes' => seg_long('m')], $owner_id, 'aqa:2');
	check($write(seg_long('m')) !== null,
		'consent from one owner never covers a process hot on someone else');

	// =====================================================================
	section('a content-free write is a named claim, not a switch');

	SealedEgressGuard::reset();
	SealedEgressGuard::noteScopeOpened($owner_id);
	SealedEgressGuard::markHot('mail:9:body');
	check(seg_refusal(function () {
		SealedEgressGuard::contentFree('vault_audit', function () {
			$row = new GeneralError(NULL);
			$row->set('err_level', 'Test');
			$row->set('err_message', 'scope=user reason=explicit_lock session=0123456789ab open_seconds=42');
			$row->save();
			harness_register_row('err_general_errors', 'err_general_error_id', (int)$row->key);
		});
	}) === null, 'a declared site writes its metadata while hot');
	check($write(seg_long('after')) !== null, 'and the rule is back the moment it returns');

	// The mail reader looks up a sealed message's sender domain; what DNS says
	// about it is public and is cached on that same hot request.
	SealedEgressGuard::reset();
	SealedEgressGuard::noteScopeOpened($owner_id);
	SealedEgressGuard::markHot('mail:9:iem_sender');
	$cap_domain = 'seg-' . bin2hex(random_bytes(4)) . '.invalid';
	$cap_store = new ReflectionMethod('DirectCapability', 'store');
	$cap_store->invoke(null, $cap_domain, array('host' => 'direct.' . $cap_domain, 'port' => 443,
		'keys' => array('k1' => base64_encode(random_bytes(32)), 'k2' => base64_encode(random_bytes(32)))));
	$cap_row = DirectCapabilityCache::forDomain($cap_domain);
	if ($cap_row !== null) {
		harness_register_row('jdc_direct_capability_cache', 'jdc_direct_capability_cache_id', (int)$cap_row->key);
	}
	check($cap_row !== null && strlen((string)$cap_row->get('jdc_keys')) > SealedEgressGuard::THRESHOLD,
		'a hot request still caches a domain\'s published Direct keys');
	$undeclared = null;
	try {
		SealedEgressGuard::contentFree('anything_else', function () {});
	} catch (InvalidArgumentException $e) {
		$undeclared = $e;
	}
	check($undeclared !== null, 'a site that is not declared is refused outright');

	VaultAudit::closed($owner_id, 'user', VaultAudit::REASON_EXPLICIT_LOCK, 'seg-session', 42);
	$audit = $db->prepare("SELECT evl_event_log_id FROM evl_event_logs
		WHERE evl_usr_user_id = ? AND evl_event = ? ORDER BY evl_event_log_id DESC LIMIT 1");
	$audit->execute([$owner_id, VaultAudit::EVENT_CLOSED]);
	$audit_id = (int)$audit->fetchColumn();
	if ($audit_id > 0) harness_register_row('evl_event_logs', 'evl_event_log_id', $audit_id);
	check($audit_id > 0, 'a vault window closing on a hot request is still audited');

	// The callers of both, enumerated: a new one is a claim worth reviewing.
	$callers = array('consentToValues(' => array(), 'contentFree(' => array());
	foreach (array('includes', 'data', 'logic', 'adm', 'ajax', 'api', 'views', 'plugins', 'utils', 'tasks') as $dir) {
		$root = PathHelper::getBasePath() . $dir;
		if (!is_dir($root)) continue;
		$scan = tree_walk($root);
		foreach ($scan as $file) {
			if ($file->getExtension() !== 'php') continue;
			$rel = ltrim(str_replace(PathHelper::getBasePath(), '', $file->getPathname()), '/');
			if (strpos($rel, '/tests/') !== false || $rel === 'includes/SealedEgressGuard.php') continue;
			$src = file_get_contents($file->getPathname());
			foreach (array_keys($callers) as $call) {
				if (strpos($src, 'SealedEgressGuard::' . $call) !== false) $callers[$call][] = $rel;
			}
		}
	}
	sort($callers['consentToValues(']);
	check($callers['consentToValues('] === array('plugins/joinery_ai/includes/ActionQueue.php',
			'plugins/mailbox/includes/MailboxSender.php'),
		'consent is given only by the action queue\'s approve step and a sent message\'s uploaded file names',
		implode(', ', $callers['consentToValues(']));
	sort($callers['contentFree(']);
	check($callers['contentFree('] === array('data/queued_emails_class.php', 'includes/VaultAudit.php', 'includes/VaultCeremonies.php', 'includes/VaultHostHealth.php',
			'includes/VaultPreviousKeys.php', 'includes/joinery_direct/DirectCapability.php',
			'plugins/mailbox/includes/MailboxAccessChanges.php', 'plugins/mailbox/includes/MailboxReadAudit.php'),
		'and only the vault audit, the vault row\'s own key writes, the mail read audit, a mailbox\'s lost address, a content-free email\'s outbox row, the Direct DNS cache and the vault host checks declare a content-free write',
		implode(', ', $callers['contentFree(']));

	// =====================================================================
	section('more than one owner means no owner');

	SealedEgressGuard::reset();
	SealedEgressGuard::noteScopeOpened($owner_id);
	SealedEgressGuard::noteScopeOpened($owner_id + 1);
	SealedEgressGuard::markHot('mail:1:body');
	check(SealedEgressGuard::ownerUserId() === null,
		'a process that read two people content can name neither, so nothing can be sealed on its behalf');

	// =====================================================================
	section('a refused log write cannot take down the request it describes');

	// Observability sits in the path of every API request, including the ones
	// that open sealed mail. A refusal there once escaped through the endpoint's
	// own error handler and killed the response instead of the log row: the
	// reader spun on "Loading…" forever and the original error was never
	// recorded. The rule still holds — the note does not get written — but the
	// caller has to survive it.
	require_once(PathHelper::getIncludePath('includes/RequestLogger.php'));

	SealedEgressGuard::reset();
	SealedEgressGuard::markHot('mail:1:iem_body_plain');
	$escaped = null;
	try {
		RequestLogger::log('test_seg', 'hot note', false,
			array('error_type' => 'ActionError', 'note' => seg_long('n')));
	} catch (Throwable $e) {
		$escaped = $e;
	}
	check($escaped === null, 'logging a long note while hot returns instead of throwing at the caller');

	$db = DbConnector::get_instance()->get_db_link();
	$row = $db->query("SELECT rql_request_log_id, rql_error_type, rql_note
			FROM rql_request_logs WHERE rql_feature = 'test_seg'
			ORDER BY rql_request_log_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
	check(!empty($row), 'the row is still written — the request is observable');
	if (!empty($row)) {
		harness_register_row('rql_request_logs', 'rql_request_log_id', (int)$row['rql_request_log_id']);
		check($row['rql_error_type'] === 'ActionError',
			'facts about the request survive: what failed is still recorded');
		check(strpos((string)$row['rql_note'], seg_long('n')) === false,
			'but the note itself never lands — the content is what the rule protects');
	}

	// Belt and braces: a refusal that is not about the note (a long action) is
	// contained the same way. Logging must never be the thing that fails a request.
	$escaped = null;
	try {
		RequestLogger::log('test_seg', seg_long('a'), false, array('error_type' => 'ActionError'));
	} catch (Throwable $e) {
		$escaped = $e;
	}
	check($escaped === null, 'any refused log write is contained, whichever column triggered it');

	SealedEgressGuard::reset();
	RequestLogger::log('test_seg', 'cold note', false,
		array('error_type' => 'ActionError', 'note' => seg_long('c')));
	$row = $db->query("SELECT rql_request_log_id, rql_note FROM rql_request_logs
			WHERE rql_feature = 'test_seg' ORDER BY rql_request_log_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
	check(!empty($row), 'a cold request still logs');
	if (!empty($row)) {
		harness_register_row('rql_request_logs', 'rql_request_log_id', (int)$row['rql_request_log_id']);
		check(strpos((string)$row['rql_note'], seg_long('c')) === 0,
			'and keeps its full note — the cost is paid only where sealed content was opened');
	}

} finally {
	// Cleanup only — never harness_finish() here. harness_finish() exit()s, so
	// calling it inside the try would swallow an in-flight exception and report a
	// short PASS. Left outside, an exception reaches the shutdown reporter.
	// Returning the process to cold matters more than usual in this suite: it is
	// the one that deliberately arms the rule, and harness teardown writes rows.
	SealedEgressGuard::reset();
}

harness_finish();
