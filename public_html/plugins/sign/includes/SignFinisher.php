<?php
/**
 * SignFinisher - makes the finished PDF once everyone has signed.
 *
 * Called by the task (SignSweep), never in a signer's request; and by
 * SignAlone, for the admin who has just signed as the only signer and is
 * waiting for it. The finished PDF is the document as sent with each filled
 * box stamped onto it, then a certificate page that says who did what and
 * when, and a seal that makes any later change detectable. It all goes through
 * PdfWriter; nothing here touches a PDF.
 *
 * With a timestamp service set (PdfSeal::timestampUrl()), the seal carries that
 * service's timestamp, and a document is never finished without it: while the
 * service does not answer, the request waits like one whose box is missing a
 * piece. The certificate names the service and cannot name the time, which is
 * only known once the file it is printed in is sealed.
 *
 * The certificate is bounded, so no signer and no long-running request can
 * make it too big to finish: it lists at most MAX_EVENTS entries.
 *
 * When it cannot be made: a piece missing on the box (`unavailable`) counts
 * for nothing and is tried again in 15 minutes. Anything else is logged,
 * counted, and tried again after 1, 5, 30 and 120 minutes; after MAX_ATTEMPTS
 * the task stops and an admin's "Try again" starts it over. Nothing a signer
 * did is lost either way: the values, the images and the log are all stored.
 *
 * @version 1.4.0 - the certificate names an administrator who sent through Log in as user
 * @version 1.3.0 - the timestamp, and where to check the file
 */
class SignFinisher {

	/** After this many failed tries the task stops and the request waits for an admin's "Try again". */
	const MAX_ATTEMPTS = 5;
	/** Minutes to wait before the next try, by the number of tries already failed. */
	const BACKOFF_MINUTES = array(1 => 1, 2 => 5, 3 => 30, 4 => 120);
	const UNAVAILABLE_RETRY_MINUTES = 15;
	/** The most log entries the certificate lists. */
	const MAX_EVENTS = 300;
	/** The certificate's page, and the space kept clear around its words, in points. */
	const CERT_PAGE = array(612, 792);
	const CERT_MARGIN = 54;

	/**
	 * Try to finish one request.
	 *
	 * @param bool $waiting the person to tell is waiting for this very answer
	 * @return string 'completed', 'unavailable', 'failed', or 'skipped' (not due, or no longer finishing)
	 */
	public static function finish(SignRequest $request, bool $waiting = false): string {
		$id = (int)$request->key;
		if ($request->status() !== SignRequest::FINISHING || (int)$request->get('snr_finish_attempts') >= self::MAX_ATTEMPTS) return 'skipped';

		try {
			$recipe = self::recipe($request);
			$made = PdfWriter::compose($recipe);
			unset($recipe);
		} catch (Throwable $e) {
			$made = array('status' => PdfWriter::FAILED, 'detail' => $e->getMessage(), 'bytes' => null, 'seal' => null);
		}

		if ($made['status'] === PdfWriter::UNAVAILABLE) {
			self::wait($id, self::UNAVAILABLE_RETRY_MINUTES, (string)$made['detail'], false);
			return 'unavailable';
		}
		if ($made['status'] !== PdfWriter::OK || !is_string($made['bytes']) || empty($made['seal']['fingerprint'])) {
			self::failed($id, (string)($made['detail'] ?? $made['status']));
			return 'failed';
		}

		try {
			$final = File::createFromBytes($made['bytes'], Sign::STORED_FINAL_NAME, 'application/pdf', User::USER_SYSTEM, array(
				'fil_source' => Sign::FILE_SOURCE,
				'fil_private' => false,
				'fil_min_permission' => Sign::SENDER_LEVEL,
			));
		} catch (Throwable $e) {
			self::failed($id, 'the finished PDF could not be stored: ' . $e->getMessage());
			return 'failed';
		}
		$sha = hash('sha256', $made['bytes']);
		$fingerprint = (string)$made['seal']['fingerprint'];
		$stamp = $made['seal']['timestamp'] ?? null;
		$final_id = (int)$final->key;

		// A final file stored by a run that dies before this commits is an
		// orphan, and the task's last step removes it.
		$done = DbConnector::transaction(function ($db) use ($id, $final_id, $sha, $fingerprint, $stamp) {
			$request = SignRequests::lock($db, $id);
			if ($request->status() !== SignRequest::FINISHING) return false;
			$request->set('snr_fil_file_id_final', $final_id);
			$request->set('snr_final_sha256', $sha);
			$request->set('snr_seal_fingerprint', $fingerprint);
			$request->set('snr_timestamp_time', $stamp['time'] ?? null);
			$request->set('snr_timestamp_by', $stamp['by'] ?? null);
			$request->set('snr_completed_time', gmdate('Y-m-d H:i:s'));
			$request->set('snr_finish_error', null);
			$request->set('snr_status', SignRequest::COMPLETED);
			$request->save();
			SignLog::append($id, null, 'completed', array('final_sha256' => $sha, 'seal_fingerprint' => $fingerprint)
				+ ($stamp !== null ? array('timestamp_time' => $stamp['time'], 'timestamp_by' => $stamp['by']) : array()), false);
			return true;
		});
		if (!$done) return 'skipped';

		$request->load();
		self::announce($request, $made['bytes'], $waiting);
		return 'completed';
	}

	/**
	 * The completion mail and the signal, for a completed request that has
	 * not had them. Each mail carries a send-once key, so a run that died
	 * part-way repeats none of them; the task calls this again for any
	 * completed request still owed.
	 *
	 * A request with an only signer is never mailed: they download it. They
	 * get the on-site notification unless they are waiting for the answer.
	 */
	public static function announce(SignRequest $request, ?string $pdf = null, bool $waiting = false): void {
		if ($request->status() !== SignRequest::COMPLETED || $request->get('snr_completed_mail_time')) return;
		if (!$request->onlySigner() && !self::mailFinished($request, $pdf)) return;
		$request->set('snr_completed_mail_time', gmdate('Y-m-d H:i:s'));
		$request->save();

		$payload = SignRequests::signal($request);
		$sender = $waiting ? null : SignPeople::liveSender($request);
		if ($sender !== null) $payload['recipients'] = array((int)$sender->key);
		SignalBus::dispatch('sign.completed', $payload);
	}

	/** Mail the finished PDF to everyone. False when it could not be read; the next run tries again. */
	private static function mailFinished(SignRequest $request, ?string $pdf): bool {
		if ($pdf === null) {
			$file = new File((int)$request->get('snr_fil_file_id_final'), true);
			$pdf = $file->read_bytes();
			if (!is_string($pdf) || $pdf === '') return false;   // storage is away
		}
		$tokens = array();
		foreach (SignTurns::signers((int)$request->key, true) as $person) {
			$minted = SignLink::mint($person);
			$tokens[(int)$person->key] = $minted['token'];
		}
		SignMail::completed($request, $pdf, $tokens);
		return true;
	}

	/** A failed try: logged, counted, and the next one put off. */
	private static function failed(int $id, string $detail): void {
		$detail = mb_substr(trim($detail) !== '' ? trim($detail) : 'no reason given', 0, 500, 'UTF-8');
		DbConnector::transaction(function ($db) use ($id, $detail) {
			$request = SignRequests::lock($db, $id);
			if ($request->status() !== SignRequest::FINISHING) return;
			$attempts = (int)$request->get('snr_finish_attempts') + 1;
			$request->set('snr_finish_attempts', $attempts);
			$request->set('snr_finish_error', $detail);
			$request->set('snr_finish_after_time', gmdate('Y-m-d H:i:s', time() + 60 * (self::BACKOFF_MINUTES[$attempts] ?? 120)));
			$request->save();
			SignLog::append($id, null, 'finish_failed', array('attempt' => $attempts, 'detail' => $detail), false);
		});
	}

	/** Put the next try off without counting this one. */
	private static function wait(int $id, int $minutes, string $detail, bool $count): void {
		DbConnector::transaction(function ($db) use ($id, $minutes, $detail) {
			$request = SignRequests::lock($db, $id);
			if ($request->status() !== SignRequest::FINISHING) return;
			$request->set('snr_finish_error', mb_substr($detail, 0, 500, 'UTF-8'));
			$request->set('snr_finish_after_time', gmdate('Y-m-d H:i:s', time() + 60 * $minutes));
			$request->save();
		});
	}

	/**
	 * The recipe PdfWriter::compose() is handed: every source page, one blank
	 * page for the certificate, a mark per filled box, then the certificate.
	 */
	public static function recipe(SignRequest $request): array {
		$id = (int)$request->key;
		$source = new File((int)$request->get('snr_fil_file_id_source'), true);
		$bytes = $source->read_bytes();
		if (!is_string($bytes) || $bytes === '') throw new RuntimeException('the document could not be read from storage');

		$page_count = count($request->pages());
		$pages = array();
		for ($n = 1; $n <= $page_count; $n++) $pages[] = array('source' => $n);
		$pages[] = array('blank' => self::CERT_PAGE);

		$signers = SignTurns::signers($id);
		$images = array();
		$has = array();
		foreach ($signers as $signer) {
			$sid = (int)$signer->key;
			foreach (array('s' => 'sns_signature_png', 'i' => 'sns_initials_png') as $which => $column) {
				$png = base64_decode((string)$signer->get($column), true);
				if (is_string($png) && $png !== '') {
					$images[$which . $sid] = $png;
					$has[$which . $sid] = true;
				}
			}
		}

		$marks = array();
		foreach (SignRequests::fields($id) as $field) {
			$sid = (int)$field->get('snf_sns_sign_signer_id');
			$kind = (string)$field->get('snf_kind');
			$x = (float)$field->get('snf_x'); $y = (float)$field->get('snf_y');
			$w = (float)$field->get('snf_w'); $h = (float)$field->get('snf_h');
			$page = (int)$field->get('snf_page');
			if ($field->isImage()) {
				$name = ($kind === SignField::SIGNATURE ? 's' : 'i') . $sid;
				if (isset($has[$name])) {
					$marks[] = array('page' => $page, 'kind' => 'image', 'image' => $name, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h);
				}
				continue;
			}
			$value = (string)$field->get('snf_value');
			if ($value === '') continue;
			if ($kind === SignField::CHECKBOX) {
				// DejaVu Sans has the tick; the plain font does not, so the writer picks DejaVu for it.
				$marks[] = array('page' => $page, 'kind' => 'text', 'text' => "\u{2713}", 'x' => $x + $w * 0.12, 'y' => $y + $h * 0.82, 'size' => max(6, $h * 0.9));
				continue;
			}
			// One line, at the box's left edge, baseline at three quarters of its height.
			$marks[] = array('page' => $page, 'kind' => 'text', 'text' => $value, 'x' => $x, 'y' => $y + $h * 0.75, 'size' => (int)$field->get('snf_size'));
		}
		$timestamp_url = PdfSeal::timestampUrl();
		$marks[] = array(
			'page' => $page_count + 1, 'kind' => 'html', 'html' => self::certificate($request, $signers, $timestamp_url),
			'x' => self::CERT_MARGIN, 'y' => self::CERT_MARGIN, 'w' => self::CERT_PAGE[0] - 2 * self::CERT_MARGIN,
			'top' => self::CERT_MARGIN, 'bottom' => self::CERT_MARGIN, 'size' => 9,
		);

		return array(
			'source' => $bytes,
			'pages'  => $pages,
			'images' => $images,
			'marks'  => $marks,
			'title'  => (string)$request->get('snr_title'),
			'seal'   => true,
			'seal_reason' => $request->onlySigner() ? 'Signed by the only signer' : 'Signed by all parties',
			'timestamp' => $timestamp_url,
		);
	}

	/**
	 * The certificate, as the writer's HTML: headings, paragraphs and tables.
	 * Every value put into it is escaped.
	 *
	 * @param SignSigner[] $signers
	 * @param string $timestamp_url the service whose timestamp the seal will carry, or ''
	 */
	public static function certificate(SignRequest $request, array $signers, string $timestamp_url = ''): string {
		$id = (int)$request->key;
		$e = function ($text): string { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
		$host = (string)parse_url(LibraryFunctions::get_absolute_url('/'), PHP_URL_HOST);
		$alone = $request->onlySigner();

		$events = array();
		foreach (new MultiSignEvent(array('sne_snr_sign_request_id' => $id), array('sne_sign_event_id' => 'ASC')) as $event) $events[] = $event;
		$sent = array();
		$names = array();
		foreach ($signers as $signer) $names[(int)$signer->key] = (string)$signer->get('sns_name');
		// When each signer opened, agreed and signed, with the address it came from.
		$acts = array();
		foreach ($events as $event) {
			$kind = (string)$event->get('sne_kind');
			if ($kind === 'sent' && !$sent) $sent = $event->detail();
			$sid = (int)$event->get('sne_sns_sign_signer_id');
			if ($sid && in_array($kind, array('link_opened', 'consented', 'signed'), true)) {
				$acts[$sid][$kind] = (string)$event->get('sne_time') . ($event->get('sne_ip') !== '' ? ' from ' . $event->get('sne_ip') : '');
			}
		}

		$h = '<h1>Certificate of completion</h1>'
			. '<p><b>' . $e($request->get('snr_title')) . '</b><br>Request ' . $id . ' at ' . $e($host) . '. All times are UTC.</p>';

		$h .= '<h3>The document</h3><table border="1" cellpadding="3">'
			. '<tr><td width="30%">Fingerprint ' . ($alone ? 'before signing' : 'as sent') . ' (SHA-256)</td><td width="70%">' . $e($request->get('snr_source_sha256')) . '</td></tr>'
			. '<tr><td>Pages</td><td>' . count($request->pages()) . '</td></tr>'
			. '<tr><td>Sent</td><td>' . ($alone ? 'Not sent: signed on ' . $e($host) . ' by its only signer'
				: $e($request->get('snr_sent_time') ? gmdate('Y-m-d H:i:s', strtotime($request->get('snr_sent_time') . ' UTC')) : '')
					. ' by ' . $e($sent['sender_name'] ?? 'an admin') . (isset($sent['sender_email']) ? ' (' . $e($sent['sender_email']) . ')' : '') . $e(SignWords::through($sent))) . '</td></tr>'
			. '</table>';

		$h .= '<h3>Signers</h3>';
		$passkeys = array();
		foreach ($signers as $signer) {
			$sid = (int)$signer->key;
			$how = SignWords::HOW[(string)$signer->get('sns_signature_how')] ?? 'made';
			$h .= '<table border="1" cellpadding="3">'
				. '<tr><td width="30%"><b>' . $e($signer->get('sns_name')) . '</b></td><td width="70%">' . $e($signer->get('sns_email')) . '</td></tr>'
				. '<tr><td>Signature</td><td>' . $e($how) . '</td></tr>'
				. ($alone ? '<tr><td>Signed in as</td><td>Account ' . (int)$signer->get('sns_usr_user_id') . ' on ' . $e($host) . '</td></tr>'
					: '<tr><td>Opened the document</td><td>' . $e($acts[$sid]['link_opened'] ?? 'not recorded') . '</td></tr>')
				. '<tr><td>Agreed to sign electronically</td><td>' . $e($acts[$sid]['consented'] ?? 'not recorded') . '</td></tr>'
				. '<tr><td>Signed</td><td>' . $e($acts[$sid]['signed'] ?? 'not recorded') . '</td></tr>';
			$proof = SignPasskey::decode($signer);
			if ($proof !== null) {
				$passkeys[] = array('name' => (string)$signer->get('sns_name'), 'proof' => $proof);
				$h .= '<tr><td>Confirmed with a passkey</td><td>Yes, on account ' . (int)$signer->get('sns_usr_user_id')
					. ', passkey enrolled ' . $e(substr((string)($proof['enrolled'] ?? ''), 0, 19)) . ' UTC; key fingerprint (SHA-256) '
					. $e(SignPasskey::keyFingerprint((string)($proof['public_key_pem'] ?? ''))) . '</td></tr>';
			}
			$h .= '</table><br>';
		}

		$h .= '<h3>What happened</h3><table border="1" cellpadding="3">';
		foreach (array_slice($events, 0, self::MAX_EVENTS) as $event) {
			$sid = (int)$event->get('sne_sns_sign_signer_id');
			$h .= '<tr><td width="24%">' . $e($event->get('sne_time')) . '</td><td width="76%">'
				. $e(SignWords::event((string)$event->get('sne_kind'), $event->detail(), $sid ? ($names[$sid] ?? '') : '')) . '</td></tr>';
		}
		$h .= '</table>';
		if (count($events) > self::MAX_EVENTS) {
			$h .= '<p>and ' . (count($events) - self::MAX_EVENTS) . ' more; the full log is kept by the site.</p>';
		}

		if ($passkeys) $h .= self::passkeySection($passkeys, $host);

		$identity = PdfSeal::identity();
		$h .= '<h3>The record</h3>'
			. '<p>The log\'s last entry when everyone had signed has the fingerprint<br>' . $e($request->get('snr_all_signed_hash')) . '</p>'
			. '<p>This file is sealed with the certificate whose SHA-256 fingerprint is<br>' . $e($identity['fingerprint'] ?? '') . '</p>'
			. '<p>The seal shows that the file has not changed since ' . $e($host) . ' wrote it. A PDF reader will show the seal\'s issuer '
			. 'as not trusted, because the certificate is this site\'s own and not one a certificate authority issued. '
			. 'Anyone can check this file at ' . $e(SignCheck::address()) . ': the page says whether ' . $e($host) . ' sealed it and whether it has changed since.</p>'
			. ($timestamp_url !== '' ? '<p>Inside the seal is a timestamp from ' . $e(PdfSeal::timestampHost($timestamp_url)) . ', a service this site does not run, '
				. 'saying when the sealed file existed. A PDF reader shows it with the seal.</p>' : '');
		return $h;
	}

	/**
	 * Each passkey signer's proof in full, and how to check it with openssl
	 * alone: the statement, the public key, and the raw assertion.
	 */
	private static function passkeySection(array $passkeys, string $host): string {
		$e = function ($text): string { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
		$block = function (string $text) use ($e): string {
			return '<font face="courier" size="7">' . nl2br($e($text)) . '</font>';
		};
		$h = '<h3>Passkey signatures</h3>'
			. '<p>Each of these signers confirmed with the passkey on their account at ' . $e($host) . ', after their device checked their fingerprint, face or PIN. '
			. 'The passkey signed the statement below; its challenge is the statement\'s SHA-256. Anyone can check it without this site:</p>'
			. '<ol><li>Save the statement exactly as printed, lines ending in a line feed and no line feed after the last. Its SHA-256, in base64url, is the challenge in the client data.</li>'
			. '<li>Decode the client data (base64url): its type is webauthn.get and its origin is https://' . $e($host) . '.</li>'
			. '<li>Decode the authenticator data and the signature (base64url). Join the authenticator data and the SHA-256 of the client data, and check the signature over them: '
			. 'openssl dgst -sha256 -verify key.pem -signature signature.der joined.bin</li>'
			. '<li>The statement\'s document_sha256 is the fingerprint at the top of this certificate.</li></ol>';
		foreach ($passkeys as $one) {
			$p = $one['proof'];
			$h .= '<h4>' . $e($one['name']) . '</h4><table border="1" cellpadding="3">'
				. '<tr><td width="22%">Statement</td><td width="78%">' . $block((string)($p['statement'] ?? '')) . '</td></tr>'
				. '<tr><td>Public key</td><td>' . $block((string)($p['public_key_pem'] ?? '')) . '</td></tr>'
				. '<tr><td>Passkey id</td><td>' . $block((string)($p['credential_id'] ?? '')) . '</td></tr>'
				. '<tr><td>Authenticator data</td><td>' . $block(chunk_split((string)($p['authenticator_data'] ?? ''), 76, "\n")) . '</td></tr>'
				. '<tr><td>Client data</td><td>' . $block(chunk_split((string)($p['client_data_json'] ?? ''), 76, "\n")) . '</td></tr>'
				. '<tr><td>Signature</td><td>' . $block(chunk_split((string)($p['signature'] ?? ''), 76, "\n")) . '</td></tr>'
				. '</table><br>';
		}
		return $h;
	}
}
