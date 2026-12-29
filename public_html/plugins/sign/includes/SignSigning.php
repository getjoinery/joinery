<?php
/**
 * SignSigning - everything a signer does, with their link as the credential.
 *
 * A signer has no account and no session. Each call carries the link's token;
 * the token is looked up by its SHA-256 and everything else follows from the
 * link's own signer and request. Writes run inside
 * a rule-checked write (SignAction::signer()), after the link has
 * been checked here.
 *
 * state() says where one link stands, and is what the page draws from: the
 * cover, the consent, the document, or a plain status. Nothing past the
 * consent step is in it until this link has consented. Consent belongs to
 * one link, never to the signer: a signer can hold several live links, and
 * anyone holding one of them must pass the disclosure for themselves.
 *
 * Whatever moves a request's status takes the request row's lock and reads
 * the state again inside it (SignRequests::lock()): the checks before the
 * lock can be overtaken by a double click, a void, a decline or an expiry.
 * Mail and signals go out after the commit, never while the lock is held.
 *
 * A signer marked to confirm with a passkey presses Finish twice in effect:
 * passkeyOptions() answers the options for their passkey to sign the
 * statement of what they are signing (SignPasskey), and finish() checks
 * that signature before writing anything.
 *
 * What does not depend on a link (entries(), proofRun(), record(),
 * allSigned(), documentState()) is shared with SignAlone, where the only
 * signer is a signed-in admin.
 *
 * @version 1.4.0 - a passkey is offered to a signer who has one, who may sign without it
 * @version 1.3.0 - the date and time box; the date boxes say the moment a passkey was asked
 * @version 1.2.0 - entries(), record() and allSigned() split out for SignAlone
 */
class SignSigning {

	/** Unknown tokens allowed per network per hour. */
	const UNKNOWN_TOKEN_LIMIT = 20;
	/** Finishes per link per hour that may reach the proof run, which starts a subprocess. */
	const FINISH_LIMIT = 10;
	/** How long a download address minted for a signer is good for. */
	const DOWNLOAD_SECONDS = 900;
	const DECLINE_REASON_MAX = 1000;

	/**
	 * The link a token names, with its signer and request.
	 *
	 * @return array{link: SignLink, signer: SignSigner, request: SignRequest}
	 * @throws SignRefusal one answer for every token that opens nothing
	 */
	public static function resolve($token): array {
		$invalid = 'This link is not valid. Open the link in the most recent email you were sent.';
		$link = SignLink::byToken($token);
		if ($link === null) {
			// Only a miss is counted and limited: a person holding a real link
			// is never locked out by someone else's guessing from the same network.
			$limit = RequestLogger::attempt_limit_state('sign_token', self::UNKNOWN_TOKEN_LIMIT, 3600, false);
			if (!$limit['allowed']) {
				throw new SignRefusal('Too many links that do not exist were tried from here. Try again in ' . max(1, (int)ceil($limit['retry_after'] / 60)) . ' minutes.');
			}
			RequestLogger::log('sign_token', 'unknown link', false, array('status_code' => 404));
			throw new SignRefusal($invalid);
		}
		$request_id = (int)$link->get('snl_snr_sign_request_id');
		$signer_id = (int)$link->get('snl_sns_sign_signer_id');
		if (!SignRequest::check_if_exists($request_id) || !SignSigner::check_if_exists($signer_id)) throw new SignRefusal($invalid);
		$request = new SignRequest($request_id, true);
		if ($request->get('snr_delete_time') || $request->status() === SignRequest::DRAFT) throw new SignRefusal($invalid);
		return array('link' => $link, 'signer' => new SignSigner($signer_id, true), 'request' => $request);
	}

	/**
	 * Where a link stands, for the page.
	 *
	 * `step` is one of: cover, consent, document (the signing steps); waiting
	 * (not this signer's turn yet); signed, finishing, completed, declined,
	 * voided, expired, revoked (a plain status).
	 */
	public static function state(array $ctx): array {
		$link = $ctx['link'];
		$signer = $ctx['signer'];
		$request = $ctx['request'];
		$status = $request->status();
		$out = array(
			'title'  => (string)$request->get('snr_title'),
			'sender' => SignMail::senderName($request),
			'name'   => (string)$signer->get('sns_name'),
			'step'   => 'revoked',
			// A passkey signer's Finish asks for their passkey first; the page
			// loads the passkey helper from the first step, as it never reloads.
			'passkey' => SignPasskey::offered($signer),
		);

		if ($link->isRevoked()) return $out;
		$signed = $signer->get('sns_status') === SignSigner::SIGNED;

		if ($status === SignRequest::COMPLETED) {
			$out['step'] = 'completed';
			$out['can_download'] = self::downloadOpen($request);
			return $out;
		}
		if (in_array($status, array(SignRequest::DECLINED, SignRequest::VOIDED, SignRequest::EXPIRED), true)) {
			$out['step'] = $status;
			return $out;
		}
		if ($status === SignRequest::FINISHING) {
			$out['step'] = 'finishing';
			return $out;
		}
		// Out for signature.
		if (self::pastLastDay($request)) {
			$out['step'] = SignRequest::EXPIRED;
			return $out;
		}
		if ($signed) {
			$out['step'] = 'signed';
			return $out;
		}
		if (!$signer->isSigner() || !SignTurns::isTurn($request, $signer)) {
			$out['step'] = 'waiting';
			return $out;
		}
		$out['expires'] = gmdate('F j, Y \\a\\t H:i', strtotime((string)$request->get('snr_expires_time') . ' UTC')) . ' UTC';
		if (!$link->get('snl_opened_time')) {
			$out['step'] = 'cover';
			return $out;
		}
		if (!$link->get('snl_consent_time')) {
			$out['step'] = 'consent';
			$out['disclosure'] = (string)$request->get('snr_disclosure');
			return $out;
		}
		$out['step'] = 'document';
		return $out + self::documentState($request, $signer);
	}

	/** Whether a signer's link may still download the finished PDF. */
	private static function downloadOpen(SignRequest $request): bool {
		$done = strtotime((string)$request->get('snr_completed_time') . ' UTC');
		$days = Sign::settingInt('sign_copy_days', 30);
		return $done !== false && time() <= $done + $days * 86400 && (int)$request->get('snr_fil_file_id_final') > 0;
	}

	/** The document step: the pages, this signer's boxes, and what others have already filled. */
	public static function documentState(SignRequest $request, SignSigner $signer): array {
		$source = new File((int)$request->get('snr_fil_file_id_source'), true);
		$mine = array();
		$others = array();
		$images = array();
		$people = array();
		foreach (SignTurns::signers((int)$request->key) as $person) $people[(int)$person->key] = $person;

		foreach (SignRequests::fields((int)$request->key) as $field) {
			$owner = (int)$field->get('snf_sns_sign_signer_id');
			$box = array(
				'id'   => (int)$field->key,
				'kind' => (string)$field->get('snf_kind'),
				'page' => (int)$field->get('snf_page'),
				'x'    => (float)$field->get('snf_x'),
				'y'    => (float)$field->get('snf_y'),
				'w'    => (float)$field->get('snf_w'),
				'h'    => (float)$field->get('snf_h'),
				'size' => (int)$field->get('snf_size'),
			);
			if ($owner === (int)$signer->key) {
				$kind = $box['kind'];
				$box['required'] = (bool)$field->get('snf_required');
				$box['label'] = (string)$field->get('snf_label');
				$box['max'] = $field->maxLength();
				// A date and time box is empty until Finish: a time shown now would not be the one printed.
				$box['value'] = $kind === SignField::DATE ? self::today($request)
					: ($kind === SignField::NAME ? mb_substr((string)$signer->get('sns_name'), 0, $box['max']) : '');
				$mine[] = $box;
				continue;
			}
			$person = $people[$owner] ?? null;
			if ($person === null || $person->get('sns_status') !== SignSigner::SIGNED) continue;
			if ($field->isImage()) {
				$which = $box['kind'] === SignField::SIGNATURE ? 's' : 'i';
				$png = (string)$person->get($which === 's' ? 'sns_signature_png' : 'sns_initials_png');
				if ($png === '') continue;
				$images[$which . $owner] = 'data:image/png;base64,' . $png;
				$box['image'] = $which . $owner;
			} else {
				$box['value'] = (string)$field->get('snf_value');
				if ($box['value'] === '') continue;
			}
			$others[] = $box;
		}
		return array(
			'file_url' => $source->mintSignedUrl('original', self::DOWNLOAD_SECONDS),
			'pages'    => $request->pages(),
			'fields'   => $mine,
			'others'   => $others,
			'images'   => $images,
			'sizes'    => array('signature' => Sign::SIGNATURE_SIZE, 'initials' => Sign::INITIALS_SIZE),
			'max_image_bytes' => Sign::MAX_IMAGE_BYTES,
		);
	}

	/** Today's date in the sender's zone, as a date box shows and stamps it. */
	public static function today(SignRequest $request, ?int $at = null): string {
		$zone = (string)$request->get('snr_timezone');
		return LibraryFunctions::convert_time(gmdate('Y-m-d H:i:s', $at ?? time()), 'UTC', $zone !== '' ? $zone : 'UTC', 'F j, Y');
	}

	/** The moment in the sender's zone, which it names, as a date and time box stamps it. */
	public static function dateAndTime(SignRequest $request, int $at): string {
		$zone = (string)$request->get('snr_timezone') ?: 'UTC';
		$utc = gmdate('Y-m-d H:i:s', $at);
		$name = LibraryFunctions::convert_time($utc, 'UTC', $zone, 'T');
		// A zone with no letters of its own answers its offset: "-03".
		if (preg_match('/^[+-]/', $name)) $name = 'UTC' . $name;
		return LibraryFunctions::convert_time($utc, 'UTC', $zone, 'F j, Y g:i A') . ' ' . $name;
	}

	// ------------------------------------------------------------------
	// The steps
	// ------------------------------------------------------------------

	/**
	 * The cover's button. A GET of the page logs nothing, because mail
	 * scanners open every link in a message; "opened" means a person pressed
	 * this. Logged once per link.
	 */
	public static function open(array $ctx): void {
		$link_id = (int)$ctx['link']->key;
		DbConnector::transaction(function ($db) use ($ctx, $link_id) {
			$request = SignRequests::lock($db, (int)$ctx['request']->key);
			$link = new SignLink($link_id, true);
			$signer = new SignSigner((int)$ctx['signer']->key, true);
			if (!self::canSign($request, $signer, $link) || $link->get('snl_opened_time')) return;
			$now = gmdate('Y-m-d H:i:s');
			$link->set('snl_opened_time', $now);
			$link->save();
			if ($signer->get('sns_status') === SignSigner::INVITED) {
				$signer->set('sns_status', SignSigner::VIEWED);
			}
			if (!$signer->get('sns_viewed_time')) $signer->set('sns_viewed_time', $now);
			if ($signer->has_unsaved_changes()) $signer->save();
			SignLog::append((int)$request->key, (int)$signer->key, 'link_opened', array('link' => $link_id));
		});
	}

	/** The consent step's tick and Continue. Logged once per link, with the disclosure's fingerprint. */
	public static function consent(array $ctx, bool $agreed): void {
		if (!$agreed) throw new SignRefusal('Tick the box to agree to use electronic records and signatures, or choose Decline.');
		$link_id = (int)$ctx['link']->key;
		DbConnector::transaction(function ($db) use ($ctx, $link_id) {
			$request = SignRequests::lock($db, (int)$ctx['request']->key);
			$link = new SignLink($link_id, true);
			$signer = new SignSigner((int)$ctx['signer']->key, true);
			if (!self::canSign($request, $signer, $link)) throw new SignRefusal('This document can no longer be signed with this link.');
			if (!$link->get('snl_opened_time')) throw new SignRefusal('Open the document first.');
			if ($link->get('snl_consent_time')) return;
			$link->set('snl_consent_time', gmdate('Y-m-d H:i:s'));
			$link->save();
			SignLog::append((int)$request->key, (int)$signer->key, 'consented', array(
				'disclosure_sha256' => hash('sha256', (string)$request->get('snr_disclosure')),
				'link' => $link_id,
			));
		});
	}

	/**
	 * Whether a request out for signature is past its last moment. The task
	 * moves it to `expired`; until its next run, or with the task stopped,
	 * this is what stops a late signature.
	 */
	public static function pastLastDay(SignRequest $request): bool {
		$until = (string)$request->get('snr_expires_time');
		return $until !== '' && strtotime($until . ' UTC') <= time();
	}

	/** Whether this link can still be used to sign: the request is out, it is this signer's turn, and they have not signed. */
	private static function canSign(SignRequest $request, SignSigner $signer, SignLink $link): bool {
		return $request->status() === SignRequest::SENT
			&& !self::pastLastDay($request)
			&& !$link->isRevoked()
			&& $signer->isSigner()
			&& $signer->get('sns_status') !== SignSigner::SIGNED
			&& SignTurns::isTurn($request, $signer);
	}

	/**
	 * Everything Finish checks before the proof run, without writing: the
	 * link may sign, and what was entered (entries()). Both Finish and a
	 * passkey signer's options call run it, so what the passkey signs is what
	 * Finish then writes.
	 *
	 * @param int $at as entries()
	 * @return array as entries()
	 * @throws SignRefusal
	 */
	public static function prepare(array $ctx, array $input, int $at): array {
		$link = $ctx['link'];
		$signer = $ctx['signer'];
		$request = $ctx['request'];
		if (!self::canSign($request, $signer, $link)) throw new SignRefusal('This document can no longer be signed with this link.');
		if (!$link->get('snl_consent_time')) throw new SignRefusal('Agree to sign electronically first.');
		return self::entries($request, $signer, $input, $at);
	}

	/**
	 * What a signer entered, checked against their own boxes, and the images.
	 * Writes nothing.
	 *
	 * @param array $input values, signature_png, initials_png, how: as finish()
	 * @param int $at the moment the date boxes say. A passkey signs what they
	 *                say, so for its answer this is when it was asked
	 *                (SignPasskey::askedAt()).
	 * @return array{fields: array, values: array, signature: ?string, initials: ?string, how: string, values_sha256: string, at: int}
	 * @throws SignRefusal
	 */
	public static function entries(SignRequest $request, SignSigner $signer, array $input, int $at): array {
		$fields = array();
		foreach (SignRequests::fields((int)$request->key) as $field) {
			if ((int)$field->get('snf_sns_sign_signer_id') === (int)$signer->key) $fields[(int)$field->key] = $field;
		}
		$sent = is_array($input['values'] ?? null) ? $input['values'] : array();
		foreach ($sent as $box_id => $unused) {
			if (!isset($fields[(int)$box_id])) throw new SignRefusal('A value was sent for a box that is not yours. Reload the page and try again.');
		}
		$needs = array('s' => false, 'i' => false);
		$values = array();
		foreach ($fields as $id => $field) {
			$kind = (string)$field->get('snf_kind');
			if ($kind === SignField::SIGNATURE) { $needs['s'] = true; continue; }
			if ($kind === SignField::INITIALS) { $needs['i'] = true; continue; }
			if ($kind === SignField::DATE) { $values[$id] = self::today($request, $at); continue; }
			if ($kind === SignField::DATETIME) { $values[$id] = self::dateAndTime($request, $at); continue; }
			$raw = $sent[$id] ?? '';
			if ($raw !== null && !is_scalar($raw)) throw new SignRefusal('A box was sent something that is not text. Reload the page and try again.');
			$value = SignRequests::line((string)$raw, 2000);
			if ($kind === SignField::CHECKBOX) {
				$value = in_array($value, array('1', 'true', 'on', 'yes'), true) ? '1' : '';
			} elseif (mb_strlen($value, 'UTF-8') > $field->maxLength()) {
				throw new SignRefusal('"' . mb_substr($value, 0, 30, 'UTF-8') . '…" is too long for its box, which holds ' . $field->maxLength() . ' characters.');
			}
			if ($value === '' && $field->get('snf_required')) {
				throw new SignRefusal($kind === SignField::CHECKBOX ? 'A required checkbox on page ' . (int)$field->get('snf_page') . ' is not ticked.'
					: 'A required box on page ' . (int)$field->get('snf_page') . ' is empty.');
			}
			$values[$id] = $value;
		}
		$signature = $needs['s'] ? self::image((string)($input['signature_png'] ?? ''), Sign::SIGNATURE_SIZE, 'signature') : null;
		$initials = $needs['i'] ? self::image((string)($input['initials_png'] ?? ''), Sign::INITIALS_SIZE, 'initials') : null;
		$how = in_array($input['how'] ?? '', array('drawn', 'typed', 'uploaded'), true) ? (string)$input['how'] : 'drawn';

		// The fingerprint of the values, as the signed log entry carries it.
		$digest = array();
		foreach ($fields as $id => $unused) {
			if (array_key_exists($id, $values)) $digest[] = $id . "\t" . $values[$id];
		}
		return array(
			'fields'        => $fields,
			'values'        => $values,
			'signature'     => $signature,
			'initials'      => $initials,
			'how'           => $how,
			'values_sha256' => hash('sha256', implode("\n", $digest)),
			'at'            => $at,
		);
	}

	/**
	 * The first press of Finish by a signer who confirms with their passkey:
	 * check everything as Finish would, then answer the options for the
	 * passkey to sign the statement.
	 *
	 * @return array{passkey_options: array}
	 */
	public static function passkeyOptions(array $ctx, array $input): array {
		$prepared = self::prepare($ctx, $input, time());
		return array('passkey_options' => SignPasskey::options($ctx, $prepared));
	}

	/**
	 * Finish and sign: one call carrying every value and the images.
	 *
	 * A signer who has a passkey here sends its answer, or says they sign
	 * without it. Saying neither is refused, so a page that never offered it
	 * cannot leave it out unsaid.
	 *
	 * @param array $input values: box id => text ('1' for a ticked checkbox); signature_png, initials_png: base64; how;
	 *                     passkey: the passkey's answer to passkeyOptions(); skip_passkey: sign without it
	 * @return array{all_signed: bool}
	 * @throws SignRefusal
	 */
	public static function finish(array $ctx, array $input): array {
		$link = $ctx['link'];
		$signer = $ctx['signer'];
		$request = $ctx['request'];
		$bound = (int)$signer->get('sns_usr_user_id') > 0;
		$offered = SignPasskey::offered($signer);
		$answered = $bound && empty($input['skip_passkey']) && (string)($input['passkey'] ?? '') !== '';
		$p = self::prepare($ctx, $input, $answered ? SignPasskey::askedAt($link) : time());
		if ($offered && !$answered && empty($input['skip_passkey'])) {
			throw new SignRefusal('You can confirm with your passkey. Press Finish again, or press "Sign without my passkey".');
		}

		// The proof run starts a subprocess, so the tries that reach it are
		// counted per link. A finish refused above cost nothing and is not.
		$link_key = 'sign_link:' . (int)$link->key;
		$limit = RequestLogger::rate_limit_state('sign_finish', self::FINISH_LIMIT, 3600, null, null, $link_key);
		if (!$limit['allowed']) {
			throw new SignRefusal('Too many tries to finish from this link. Try again in ' . max(1, (int)ceil($limit['retry_after'] / 60)) . ' minutes.');
		}
		RequestLogger::log('sign_finish', 'finish', true, array('key' => $link_key));

		// The passkey signs the statement of exactly this.
		$passkey = $answered ? SignPasskey::confirm($ctx, $p, $input['passkey']) : null;
		self::proofRun($p);

		$request_id = (int)$request->key;
		$signer_id = (int)$signer->key;
		$link_id = (int)$link->key;
		$result = DbConnector::transaction(function ($db) use ($request_id, $signer_id, $link_id, $p, $passkey, $bound, $offered) {
			// The checks above ran before the lock. Read it all again.
			$request = SignRequests::lock($db, $request_id);
			$signer = new SignSigner($signer_id, true);
			$link = new SignLink($link_id, true);
			if (!self::canSign($request, $signer, $link) || !$link->get('snl_consent_time')) {
				throw new SignRefusal($signer->get('sns_status') === SignSigner::SIGNED
					? 'You have already signed this document.' : 'This document can no longer be signed with this link.');
			}
			$entry = array('link' => $link_id);
			if ($passkey === null) {
				if ($bound) $entry['passkey'] = $offered ? 'skipped' : 'unavailable';
			} else {
				// Used once: the nonce the passkey signed must still be the link's, and goes now.
				if (!hash_equals((string)$link->get('snl_passkey_nonce'), $passkey['nonce'])) {
					throw new SignRefusal('Your entries changed after your passkey confirmed them, or it took too long. Press Finish again.');
				}
				$link->set('snl_passkey_nonce', null);
				$link->set('snl_passkey_nonce_time', null);
				$link->save();
				$entry += SignPasskey::keep($signer, $passkey);
			}
			self::record($request, $signer, $p, (string)$link->get('snl_consent_time'), $entry);

			if (!SignTurns::current($request)) {
				self::allSigned($request, time());
				return array('all_signed' => true, 'due' => array());
			}
			return array('all_signed' => false, 'due' => SignTurns::inviteDue($request));
		});

		// After the commit, never while the lock is held.
		$request->load();
		SignMail::invitations($request, $result['due']);
		SignalBus::dispatch('sign.signed', SignRequests::signal($request));
		return array('all_signed' => $result['all_signed']);
	}

	/**
	 * Write a signer's entries and images, mark them signed and log it.
	 * Inside the caller's transaction, with the request locked and $p checked
	 * (entries(), proofRun()).
	 *
	 * @param array $p entries()'s answer
	 * @param array $entry what else the `signed` log entry says
	 */
	public static function record(SignRequest $request, SignSigner $signer, array $p, string $consent_time, array $entry): void {
		foreach ($p['fields'] as $id => $field) {
			if (!array_key_exists($id, $p['values'])) continue;
			$field->set('snf_value', $p['values'][$id]);
			$field->save();
		}
		$signer->set('sns_status', SignSigner::SIGNED);
		$signer->set('sns_signed_time', gmdate('Y-m-d H:i:s'));
		$signer->set('sns_consent_time', $consent_time);
		if ($p['signature'] !== null) $signer->set('sns_signature_png', base64_encode($p['signature']));
		if ($p['initials'] !== null) $signer->set('sns_initials_png', base64_encode($p['initials']));
		$signer->set('sns_signature_how', $p['how']);
		$signer->set('sns_signed_ip', Sign::ip());
		$signer->set('sns_signed_agent', Sign::agent());
		$signer->save();
		SignLog::append((int)$request->key, (int)$signer->key, 'signed', $entry + array(
			'how'              => $p['how'],
			'initials_sha256'  => $p['initials'] !== null ? hash('sha256', $p['initials']) : null,
			'signature_sha256' => $p['signature'] !== null ? hash('sha256', $p['signature']) : null,
			'values_sha256'    => $p['values_sha256'],
		));
	}

	/**
	 * Nobody is left to sign: log it and hand the request to the finisher.
	 * Inside the caller's transaction, with the request locked.
	 *
	 * @param int $finish_from the moment from which the task may make the finished PDF
	 */
	public static function allSigned(SignRequest $request, int $finish_from): void {
		$all = SignLog::append((int)$request->key, null, 'all_signed', array(), false);
		$request->set('snr_all_signed_hash', (string)$all->get('sne_hash'));
		$request->set('snr_status', SignRequest::FINISHING);
		$request->set('snr_finish_attempts', 0);
		$request->set('snr_finish_after_time', gmdate('Y-m-d H:i:s', $finish_from));
		$request->save();
	}

	/**
	 * A signature or initials image as bytes, checked without parsing it: at
	 * most 100 KB, a PNG by its first eight bytes, and its header says exactly
	 * the size the page draws. The width and height are two numbers at fixed
	 * places in the first 24 bytes; reading them is not parsing the picture,
	 * which stays the jail's job (the proof run).
	 */
	private static function image(string $base64, array $size, string $what): string {
		if ($base64 === '') throw new SignRefusal('Your ' . $what . ' is missing. Add it and try again.');
		if (strlen($base64) > (int)ceil(Sign::MAX_IMAGE_BYTES * 4 / 3) + 16) throw new SignRefusal('Your ' . $what . ' picture is too large.');
		$bytes = base64_decode($base64, true);
		if ($bytes === false || strlen($bytes) > Sign::MAX_IMAGE_BYTES) throw new SignRefusal('Your ' . $what . ' picture is too large.');
		if (strlen($bytes) < 24 || substr($bytes, 0, 8) !== "\x89PNG\r\n\x1a\n" || substr($bytes, 12, 4) !== 'IHDR') {
			throw new SignRefusal('Your ' . $what . ' could not be read. Draw or type it again.');
		}
		$dims = unpack('Nw/Nh', substr($bytes, 16, 8));
		if ((int)$dims['w'] !== $size[0] || (int)$dims['h'] !== $size[1]) {
			throw new SignRefusal('Your ' . $what . ' could not be read. Draw or type it again.');
		}
		return $bytes;
	}

	/**
	 * The same door the finished PDF goes through, now: one blank page with
	 * this signer's images and texts. A picture the writer cannot read, or a
	 * character it cannot print, is refused to the person who can fix it, and
	 * never breaks the finished document for everyone later.
	 *
	 * @param array $p entries()'s answer
	 * @throws SignRefusal
	 */
	public static function proofRun(array $p): void {
		$signature = $p['signature'];
		$initials = $p['initials'];
		$images = array();
		$marks = array();
		if ($signature !== null) {
			$images['s'] = $signature;
			$marks[] = array('page' => 1, 'kind' => 'image', 'image' => 's', 'x' => 36, 'y' => 36, 'w' => 150, 'h' => 50);
		}
		if ($initials !== null) {
			$images['i'] = $initials;
			$marks[] = array('page' => 1, 'kind' => 'image', 'image' => 'i', 'x' => 220, 'y' => 36, 'w' => 60, 'h' => 40);
		}
		// Every value is proofed: 70 to a page, as many pages as that takes.
		$page = 1;
		$y = 120;
		foreach ($p['values'] as $id => $value) {
			if ($value === '' || $p['fields'][$id]->get('snf_kind') === SignField::CHECKBOX) continue;
			if ($y > 750) { $page++; $y = 40; }
			$marks[] = array('page' => $page, 'kind' => 'text', 'text' => $value, 'x' => 36, 'y' => $y, 'size' => 8);
			$y += 10;
		}
		if (!$marks) return;
		$proof = PdfWriter::compose(array('pages' => array_fill(0, $page, array('blank' => array(612, 792))), 'images' => $images, 'marks' => $marks));
		if ($proof['status'] === PdfWriter::UNAVAILABLE) {
			throw new SignRefusal('This site cannot take signatures right now. Try again later; nothing was lost.');
		}
		if ($proof['status'] !== PdfWriter::OK) {
			throw new SignRefusal('Your signature picture could not be read. Draw or type it again.');
		}
		if ((string)$proof['replaced'] !== '') {
			throw new SignRefusal('These characters cannot be printed: ' . $proof['replaced'] . '. Replace them and try again.');
		}
	}

	/**
	 * Decline, with a reason. The request stops for everyone; the sender and
	 * those who had already signed are told.
	 */
	public static function decline(array $ctx, string $reason): void {
		$reason = mb_substr(trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', mb_scrub($reason, 'UTF-8'))), 0, self::DECLINE_REASON_MAX, 'UTF-8');
		$request_id = (int)$ctx['request']->key;
		$signer_id = (int)$ctx['signer']->key;
		$link_id = (int)$ctx['link']->key;
		DbConnector::transaction(function ($db) use ($request_id, $signer_id, $link_id, $reason) {
			$request = SignRequests::lock($db, $request_id);
			$signer = new SignSigner($signer_id, true);
			$link = new SignLink($link_id, true);
			if (!self::canSign($request, $signer, $link)) throw new SignRefusal('This document can no longer be declined with this link.');
			if (!$link->get('snl_consent_time') && !$link->get('snl_opened_time')) throw new SignRefusal('Open the document first.');
			$signer->set('sns_status', SignSigner::DECLINED);
			$signer->set('sns_decline_reason', $reason);
			$signer->save();
			$request->set('snr_status', SignRequest::DECLINED);
			$request->save();
			SignLog::append($request_id, $signer_id, 'declined', array('link' => $link_id, 'reason' => $reason));
		});
		$request = new SignRequest($request_id, true);
		SignMail::declined($request, new SignSigner($signer_id, true));
		$payload = SignRequests::signal($request);
		$sender = SignPeople::liveSender($request);
		if ($sender !== null) $payload['recipients'] = array((int)$sender->key);
		SignalBus::dispatch('sign.declined', $payload);
	}

	/**
	 * A download address for the finished PDF, good for 15 minutes, minted on
	 * the button press and logged (up to a number per signer, so a signer
	 * cannot fill the log).
	 *
	 * @return array{url: string, name: string}
	 */
	public static function download(array $ctx): array {
		$request = $ctx['request'];
		$signer = $ctx['signer'];
		if ($ctx['link']->isRevoked() || $request->status() !== SignRequest::COMPLETED) {
			throw new SignRefusal('The finished document is not available from this link.');
		}
		if (!self::downloadOpen($request)) {
			throw new SignRefusal('This link no longer downloads the document. Ask the sender for a copy.');
		}
		$file = new File((int)$request->get('snr_fil_file_id_final'), true);
		$request_id = (int)$request->key;
		$signer_id = (int)$signer->key;
		if (SignLog::count($request_id, 'copy_downloaded', $signer_id) < SignLog::MAX_DOWNLOADS_LOGGED) {
			SignLog::append($request_id, $signer_id, 'copy_downloaded', array('link' => (int)$ctx['link']->key));
		}
		return array(
			'url'  => $file->mintSignedUrl('original', self::DOWNLOAD_SECONDS),
			'name' => self::downloadName($request),
		);
	}

	/** The name a downloaded or attached copy carries: the title, as a safe file name. */
	public static function downloadName(SignRequest $request): string {
		$name = trim((string)preg_replace('/[^\p{L}\p{N} ._()-]+/u', ' ', (string)$request->get('snr_title')));
		$name = trim((string)preg_replace('/\s+/', ' ', $name), ' .');
		return ($name !== '' ? mb_substr($name, 0, 120, 'UTF-8') : 'Document') . ' (signed).pdf';
	}
}
