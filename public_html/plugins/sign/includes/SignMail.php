<?php
/**
 * SignMail - every email the plugin sends.
 *
 * Sent to addresses with no account, the way a mailing-list confirmation is:
 * the site's blank template with a subject and a body built here. From is the
 * site's default sender; Reply-To is the request's sender, so a signer's reply
 * reaches a person. Every value put into a body is escaped.
 *
 * The sender, at mail time: a request outlives its sender's standing, so mail
 * "to the sender" and the Reply-To go out only while that account is live and
 * still an admin (SignPeople::liveSender()). The name in "{name} sent you"
 * comes from the log's `sent` entry, so it does not change or vanish.
 *
 * Mail is sent after the transaction that caused it has committed, never
 * while a lock is held. A failure to send is logged and never undoes what
 * happened: the sender can remind.
 *
 * @version 1.1.0
 */
class SignMail {

	/**
	 * The largest finished PDF attached to the completion mail. A message the
	 * queue has to store for a retry is capped at 1 MiB, so a bigger
	 * attachment would be sent once and could not be retried.
	 */
	const MAX_ATTACHMENT_BYTES = 716800;

	/** Where a signer's link points. The token goes after the `?`, which no page view records. */
	public static function linkUrl(string $token): string {
		return LibraryFunctions::get_absolute_url('/sign/d?t=' . $token);
	}

	/** The sender's name as it stood at send, from the log. */
	public static function senderName(SignRequest $request): string {
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			"SELECT sne_detail FROM sne_sign_events WHERE sne_snr_sign_request_id = ? AND sne_kind = 'sent' ORDER BY sne_sign_event_id ASC LIMIT 1");
		$q->execute(array((int)$request->key));
		$detail = json_decode((string)$q->fetchColumn(), true);
		$name = is_array($detail) ? trim((string)($detail['sender_name'] ?? '')) : '';
		return $name !== '' ? $name : self::siteName();
	}

	public static function siteName(): string {
		$name = trim(html_entity_decode((string)Globalvars::get_instance()->get_setting('site_name', true, true), ENT_QUOTES, 'UTF-8'));
		return $name !== '' ? $name : (string)parse_url(LibraryFunctions::get_absolute_url('/'), PHP_URL_HOST);
	}

	/**
	 * The invitations for signers whose turn has just come.
	 *
	 * @param array<int, array{signer: SignSigner, token: string}> $due from SignTurns::inviteDue()
	 */
	public static function invitations(SignRequest $request, array $due): void {
		foreach ($due as $one) {
			self::invitation($request, $one['signer'], $one['token'], false);
		}
	}

	/** "{sender} sent you {title} to sign", the note, a button. A reminder adds how to stop them. */
	public static function invitation(SignRequest $request, SignSigner $signer, string $token, bool $reminder): bool {
		$sender = self::senderName($request);
		$title = (string)$request->get('snr_title');
		$url = self::linkUrl($token);
		$note = trim((string)$request->get('snr_message'));

		$body = '<p>Hello ' . self::e((string)$signer->get('sns_name')) . ',</p>'
			. '<p>' . ($reminder ? 'A reminder: ' : '') . self::e($sender) . ' sent you <strong>' . self::e($title) . '</strong> to sign.</p>';
		if ($note !== '') {
			$body .= '<blockquote>' . nl2br(self::e($note)) . '</blockquote>';
		}
		$body .= self::button($url, 'Review and sign')
			. '<p>This link is yours alone. Anyone who has it can sign as you, so do not forward this email.</p>';
		if (SignPasskey::offered($signer)) {
			$body .= '<p>When you sign, you can confirm with the passkey on your ' . self::e(SignPasskey::host()) . ' account.</p>';
		}
		$expires = (string)$request->get('snr_expires_time');
		if ($expires !== '') {
			$body .= '<p>It can be signed until ' . self::e(gmdate('F j, Y \\a\\t H:i', strtotime($expires . ' UTC'))) . ' UTC.</p>';
		}
		if ($reminder) {
			$body .= '<p>If you will not sign, open the link and choose Decline; the reminders stop.</p>';
		}
		$subject = ($reminder ? 'Reminder: ' : '') . $sender . ' sent you ' . $title . ' to sign';
		return self::send($request, (string)$signer->get('sns_email'), $subject, $body);
	}

	/** Where an admin sees a request. */
	public static function adminUrl(SignRequest $request): string {
		return LibraryFunctions::get_absolute_url('/plugins/sign/admin/admin_sign_view?id=' . (int)$request->key);
	}

	/** Every person of a request, signers and copy recipients. @return SignSigner[] */
	private static function people(SignRequest $request): array {
		return SignTurns::signers((int)$request->key, true);
	}

	/** The sender's address while mail may still go to them, or null. */
	private static function senderAddress(SignRequest $request): ?string {
		$sender = SignPeople::liveSender($request);
		return $sender === null ? null : (string)$sender->get('usr_email');
	}

	/**
	 * A signer declined: the sender, and signers who had already signed, are
	 * told, with the reason.
	 */
	public static function declined(SignRequest $request, SignSigner $who): void {
		$title = (string)$request->get('snr_title');
		$reason = trim((string)$who->get('sns_decline_reason'));
		$body = '<p><strong>' . self::e((string)$who->get('sns_name')) . '</strong> declined to sign <strong>' . self::e($title) . '</strong>.</p>'
			. ($reason !== '' ? '<blockquote>' . nl2br(self::e($reason)) . '</blockquote>' : '')
			. '<p>Signing has stopped for everyone. Nothing was completed.</p>';
		$subject = (string)$who->get('sns_name') . ' declined to sign ' . $title;
		$to = self::senderAddress($request);
		if ($to !== null) {
			self::send($request, $to, $subject, $body . '<p><a href="' . self::e(self::adminUrl($request)) . '">Open the request</a></p>');
		}
		foreach (self::people($request) as $person) {
			if ($person->isSigner() && $person->get('sns_status') === SignSigner::SIGNED) {
				self::send($request, (string)$person->get('sns_email'), $subject, '<p>Hello ' . self::e((string)$person->get('sns_name')) . ',</p>' . $body);
			}
		}
	}

	/** The sender cancelled: everyone who had been invited is told, with the reason. */
	public static function voided(SignRequest $request, string $reason): void {
		$title = (string)$request->get('snr_title');
		$body = '<p>' . self::e(self::senderName($request)) . ' cancelled the request to sign <strong>' . self::e($title) . '</strong>.</p>'
			. (trim($reason) !== '' ? '<blockquote>' . nl2br(self::e(trim($reason))) . '</blockquote>' : '')
			. '<p>There is nothing more for you to do. Any link you were sent no longer opens the document for signing.</p>';
		foreach (self::people($request) as $person) {
			if ($person->isSigner() && $person->get('sns_invited_time')) {
				self::send($request, (string)$person->get('sns_email'), 'Cancelled: ' . $title, '<p>Hello ' . self::e((string)$person->get('sns_name')) . ',</p>' . $body);
			}
		}
	}

	/** A request passed its last day: the sender is told. */
	public static function expired(SignRequest $request): void {
		$to = self::senderAddress($request);
		if ($to === null) return;
		$title = (string)$request->get('snr_title');
		$waiting = array();
		foreach (self::people($request) as $person) {
			if ($person->isSigner() && $person->get('sns_status') !== SignSigner::SIGNED) $waiting[] = self::e((string)$person->get('sns_name'));
		}
		$body = '<p><strong>' . self::e($title) . '</strong> expired before everyone signed.</p>'
			. ($waiting ? '<p>Not signed: ' . implode(', ', $waiting) . '.</p>' : '')
			. '<p>To try again, open the request and choose Copy as new draft.</p>'
			. '<p><a href="' . self::e(self::adminUrl($request)) . '">Open the request</a></p>';
		self::send($request, $to, 'Expired: ' . $title, $body);
	}

	/**
	 * Everyone has signed and the finished PDF exists: every signer, every
	 * copy recipient and the sender get it. Attached only when it is small
	 * enough for a message the queue may have to store for a retry; the link
	 * is carried either way. Each is sent once, whatever happens to the run
	 * that sends it.
	 *
	 * @param array<int,string> $tokens signer id => a fresh link token for that person
	 */
	public static function completed(SignRequest $request, string $pdf, array $tokens): void {
		$title = (string)$request->get('snr_title');
		$name = SignSigning::downloadName($request);
		$attach = strlen($pdf) <= self::MAX_ATTACHMENT_BYTES;
		$days = Sign::settingInt('sign_copy_days', 30);
		$subject = 'Signed by everyone: ' . $title;
		$more = function (string $once) use ($attach, $pdf, $name) {
			return function (EmailMessage $message) use ($once, $attach, $pdf, $name) {
				$message->once($once);
				if ($attach) $message->attachData($pdf, $name, 'application/pdf');
			};
		};
		$intro = '<p><strong>' . self::e($title) . '</strong> has been signed by everyone.</p>'
			. '<p>' . ($attach ? 'The finished document is attached.' : 'The finished document is too large to attach; download it with the button below.')
			. ' It carries each signature, a certificate page that says who did what and when, and a seal that makes any later change detectable.</p>';
		foreach (self::people($request) as $person) {
			$token = $tokens[(int)$person->key] ?? null;
			if ($token === null) continue;
			$body = '<p>Hello ' . self::e((string)$person->get('sns_name')) . ',</p>' . $intro
				. self::button(self::linkUrl($token), 'Download the finished document')
				. '<p>The link works for ' . $days . ' days. Keep the copy you download: it is yours.</p>';
			self::send($request, (string)$person->get('sns_email'), $subject, $body, $more('sign-completed-' . (int)$person->key));
		}
		$to = self::senderAddress($request);
		if ($to !== null) {
			self::send($request, $to, $subject, $intro . '<p><a href="' . self::e(self::adminUrl($request)) . '">Open the request</a></p>', $more('sign-completed-sender'));
		}
	}

	/** One message, tied to its request, with the sender as Reply-To while they are still an admin. */
	private static function send(SignRequest $request, string $to, string $subject, string $body, ?callable $more = null): bool {
		try {
			$subject = mb_substr((string)preg_replace('/\s+/u', ' ', $subject), 0, 200, 'UTF-8');
			$message = EmailMessage::fromTemplate('blank_template', array('subject' => $subject, 'body' => $body));
			$message->subject($subject)->to($to)->about($request);
			$sender = SignPeople::liveSender($request);
			if ($sender !== null) $message->replyTo((string)$sender->get('usr_email'));
			if ($more !== null) $more($message);
			return (bool)(new EmailSender())->send($message);
		} catch (Throwable $e) {
			error_log('[sign] mail about request ' . (int)$request->key . ' was not sent: ' . $e->getMessage());
			return false;
		}
	}

	private static function button(string $url, string $label): string {
		$href = self::e($url);
		return '<p><a href="' . $href . '" style="display:inline-block;padding:12px 22px;background:#1a56db;color:#ffffff;'
			. 'text-decoration:none;border-radius:6px;font-weight:bold">' . self::e($label) . '</a></p>'
			. '<p style="font-size:13px;color:#555555">Or open this address: <a href="' . $href . '">' . $href . '</a></p>';
	}

	private static function e(string $text): string {
		return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
	}
}
