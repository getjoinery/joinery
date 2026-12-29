<?php
/**
 * Shared fixtures for the Joinery Sign suites. Not a test (no header, not
 * *_test.php): each suite requires it after harness_boot() and
 * harness_test_mode().
 *
 * sign_call() runs an API action's logic the way the API does, under a
 * simulated session for the given person. sign_upload() stands in for the
 * chunked upload: it stores bytes the way UploadPurposeRegistry::finalize()
 * does, with the purpose's own restrictions.
 */

require_once(__DIR__ . '/../../../tests/fixtures/pdf/pdf_fixtures.php');
// A task class is loaded by the task runner, not by name.
require_once(__DIR__ . '/../tasks/SignSweep.php');

// A sealing identity of this run's own, in memory: the suites must not depend
// on what the test database's copy of the stored one happens to hold (another
// suite empties and refills it).
(function () {
	$minted = PdfSeal::mint('sign.test');
	$identity = is_array($minted) ? PdfSeal::fromPem((string)$minted['certificate'], (string)$minted['key']) : null;
	if ($identity === null) return;
	$p = new ReflectionProperty('PdfSeal', 'identity');
	$p->setValue(null, $identity);
})();

// No suite asks a real timestamp service. One that needs timestamps names a
// stand-in (tests/lib/fake_timestamp_service.php). A space, because a blank
// override would read the stored setting.
harness_set_setting_mem(PdfSeal::TIMESTAMP_SETTING, ' ');

/** The first column of the first row of a query (or null). */
function sign_scalar(string $sql, array $params = array()) {
	$q = DbConnector::get_instance()->get_db_link()->prepare($sql);
	$q->execute($params);
	$value = $q->fetchColumn();
	return $value === false ? null : $value;
}

/**
 * Run a sender's action as a person and return its LogicResult.
 *
 * The input goes through the action's own declared schema first, the way the
 * API puts it through (ApiLogicEndpoint): a field the schema drops or
 * refuses is dropped or refused here too.
 */
function sign_call(string $action, int $user_id, array $input): LogicResult {
	require_once(PathHelper::getIncludePath('plugins/sign/logic/' . $action . '_logic.php'));
	$input = sign_through_schema($action, $input);
	if ($input instanceof LogicResult) return $input;
	$session = SessionControl::get_instance();
	$session->set_api_user($user_id, null);
	try {
		return call_user_func($action . '_logic', $input);
	} finally {
		$session->clear_api_user();
	}
}

/** The input as the API would hand it to the action, or an error result when the schema refuses it. */
function sign_through_schema(string $action, array $input) {
	$meta = call_user_func($action . '_logic_descriptor');
	if (empty($meta['input'])) return $input;
	try {
		return array_merge($input, DescriptorValidator::coerce(array('input' => $meta['input']), $input));
	} catch (InvalidArgumentException $e) {
		return LogicResult::error($e->getMessage());
	}
}

/** The data of a successful result, failing the check if the action was refused. */
function sign_ok(LogicResult $result, string $label): array {
	check($result->error === null, $label, (string)$result->error);
	return is_array($result->data) ? $result->data : array();
}

/** Did the action refuse, with a message containing $needle (any message if empty)? */
function sign_refused(LogicResult $result, string $label, string $needle = ''): void {
	$refused = $result->error !== null && ($needle === '' || stripos((string)$result->error, $needle) !== false);
	check($refused, $label, 'error=' . var_export($result->error, true));
}

/** A PDF as it lands from the chunked upload: the purpose's own columns, owned by the uploader. */
function sign_upload(int $user_id, string $bytes, string $name = 'Agreement.pdf'): File {
	$spec = UploadPurposeRegistry::get(Sign::UPLOAD_PURPOSE);
	$restrictions = (array)($spec['restrictions'] ?? array());
	$restrictions['fil_source'] = $spec['source'];
	$file = File::createFromBytes($bytes, $name, 'application/pdf', $user_id, $restrictions);
	$id = (int)$file->key;
	// The task may have removed it already.
	harness_defer(function () use ($id) {
		if (File::check_if_exists($id)) (new File($id, true))->permanent_delete();
	});
	return $file;
}

/** A draft request made from a fixture PDF by $user_id, registered for teardown. */
function sign_draft(int $user_id, string $words = 'Agreement between two parties', string $title = ''): SignRequest {
	$upload = sign_upload($user_id, pdffix_simple($words));
	$session = SessionControl::get_instance();
	$session->set_api_user($user_id, null);
	try {
		$request = SignRequests::createFromUpload((int)$upload->key, $user_id, $title);
	} finally {
		$session->clear_api_user();
	}
	sign_register($request);
	return $request;
}

/** Remove a request, its rows and its files at teardown. */
function sign_register(SignRequest $request): void {
	$id = (int)$request->key;
	harness_defer(function () use ($id) {
		if (!SignRequest::check_if_exists($id)) return;
		$request = new SignRequest($id, true);
		$request->permanent_delete();
	});
}

/** Whether the qpdf program is here, which every request needs (the upload is normalized). */
function sign_can_prepare(): bool {
	return !empty(PdfWriter::available()['sources']);
}

/**
 * Catch every email instead of sending it. Each caught message is
 * ['to' => address, 'subject' => ..., 'html' => ..., 'reply_to' => ..., 'attachments' => [...], 'once' => key].
 * Returns a function that gives back, and empties, what was caught.
 */
function sign_capture_mail(): callable {
	$GLOBALS['__sign_mail'] = array();
	EmailSender::$capture = function ($template, $to, $vars, $message) {
		$GLOBALS['__sign_mail'][] = array(
			'to'          => is_array($to) ? (string)($to['email'] ?? reset($to)) : (string)$to,
			'subject'     => (string)$message->getSubject(),
			'html'        => (string)$message->getHtmlBody(),
			'reply_to'    => $message->getReplyTo(),
			'attachments' => $message->getAttachments(),
			'once'        => $message->getOnceKey(),
		);
		return true;
	};
	harness_defer(function () { EmailSender::$capture = null; });
	return function (): array {
		$caught = $GLOBALS['__sign_mail'];
		$GLOBALS['__sign_mail'] = array();
		return $caught;
	};
}

/** The signer's link token in a caught message's body, or ''. */
function sign_token_in(array $mail): string {
	return preg_match('~/sign/d\?t=([0-9a-f]{64})~', (string)$mail['html'], $m) ? $m[1] : '';
}

/**
 * A draft with people and boxes, saved through the editor's own action.
 * $people: list of [name, email, order, role]. Each signer gets a signature
 * box and a date box on page 1.
 *
 * @return array{request: SignRequest, state: array}
 */
function sign_laid_out(int $user_id, array $people, array $options = array()): array {
	$request = sign_draft($user_id, $options['words'] ?? 'Agreement between two parties');
	$signers = array();
	$fields = array();
	foreach ($people as $n => $p) {
		$role = $p[3] ?? 'signer';
		$signers[] = array('key' => 'p' . $n, 'role' => $role, 'name' => $p[0], 'email' => $p[1], 'order' => $p[2] ?? 1);
		if ($role !== 'signer') continue;
		$fields[] = array('key' => 'b' . $n . 's', 'signer' => 'p' . $n, 'kind' => 'signature', 'page' => 1, 'x' => 72, 'y' => 500 + 70 * $n, 'w' => 150, 'h' => 50);
		$fields[] = array('key' => 'b' . $n . 'd', 'signer' => 'p' . $n, 'kind' => 'date', 'page' => 1, 'x' => 300, 'y' => 520 + 70 * $n, 'w' => 100, 'h' => 16);
	}
	$state = sign_ok(sign_call('request_save', $user_id, array('request_id' => (int)$request->key, 'signers' => $signers, 'fields' => $fields) + $options),
		'fixture: a draft with ' . count($people) . ' people is laid out');
	$request->load();
	return array('request' => $request, 'state' => $state);
}

/** Run a signer's action the way the API does: no session, the token in the body, the input through the schema. */
function sign_signer_call(string $action, string $token, array $input = array()): LogicResult {
	require_once(PathHelper::getIncludePath('plugins/sign/logic/' . $action . '_logic.php'));
	$input = sign_through_schema($action, array('token' => $token) + $input);
	if ($input instanceof LogicResult) return $input;
	return call_user_func($action . '_logic', $input);
}

/** The step a link stands at, or 'REFUSED: ...'. */
function sign_step(string $token): string {
	$r = sign_signer_call('signer_state', $token);
	return $r->error !== null ? 'REFUSED: ' . $r->error : (string)($r->data['state']['step'] ?? '?');
}

/**
 * A real PNG of the given size, made without an image library: transparent,
 * with a dark diagonal stroke. Base64, as the page sends it.
 */
function sign_png(int $width, int $height, bool $noisy = false): string {
	$raw = '';
	for ($y = 0; $y < $height; $y++) {
		$raw .= "\0";
		for ($x = 0; $x < $width; $x++) {
			if ($noisy) {
				$raw .= random_bytes(3) . "\xFF";
			} else {
				$raw .= abs($x - $y * 2) < 3 ? "\x0B\x1F\x5C\xFF" : "\0\0\0\0";
			}
		}
	}
	$chunk = function (string $type, string $data): string {
		return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
	};
	return base64_encode("\x89PNG\r\n\x1a\n"
		. $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
		. $chunk('IDAT', gzcompress($raw, $noisy ? 0 : 9))
		. $chunk('IEND', ''));
}

/**
 * A request sent to the given people, with each signer's link token read out
 * of their invitation. $people as for sign_laid_out().
 *
 * @return array{request: SignRequest, tokens: array<string,string>, state: array}
 */
function sign_sent(int $user_id, array $people, array $options = array(), ?callable $caught = null): array {
	$caught = $caught ?? sign_capture_mail();
	$caught();
	$l = sign_laid_out($user_id, $people, $options);
	sign_ok(sign_call('request_send', $user_id, array('request_id' => (int)$l['request']->key, 'confirm' => true)), 'fixture: the request is sent');
	$tokens = array();
	foreach ($caught() as $mail) $tokens[$mail['to']] = sign_token_in($mail);
	$l['request']->load();
	return array('request' => $l['request'], 'tokens' => $tokens, 'state' => $l['state']);
}

/** Take a link from its cover through consent, and sign with a drawn signature. Returns the finish result. */
function sign_through(string $token, array $values = array(), bool $initials = false): LogicResult {
	sign_signer_call('signer_open', $token);
	sign_signer_call('signer_consent', $token, array('agree' => true));
	$input = array('values' => $values, 'signature_png' => sign_png(600, 200), 'how' => 'drawn');
	if ($initials) $input['initials_png'] = sign_png(300, 200);
	return sign_signer_call('signer_finish', $token, $input);
}
