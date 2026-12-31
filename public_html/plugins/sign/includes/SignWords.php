<?php
/**
 * SignWords - what a status and a log entry are called on a page, in a mail
 * and on the certificate.
 *
 * One place, so the admin's page, the signer's page and the finished PDF use
 * the same words for the same thing.
 *
 * @version 1.4.0 - an entry made through Log in as user names the administrator
 * @version 1.3.0 - the timestamp in the completed entry
 */
class SignWords {

	const REQUEST_STATUS = array(
		SignRequest::DRAFT     => 'Draft',
		SignRequest::SENT      => 'Out for signature',
		SignRequest::FINISHING => 'Everyone has signed; the finished PDF is being made',
		SignRequest::COMPLETED => 'Completed',
		SignRequest::DECLINED  => 'Declined',
		SignRequest::VOIDED    => 'Cancelled',
		SignRequest::EXPIRED   => 'Expired',
	);

	const SIGNER_STATUS = array(
		SignSigner::WAITING  => 'Waiting for their turn',
		SignSigner::INVITED  => 'Invited',
		SignSigner::VIEWED   => 'Opened',
		SignSigner::SIGNED   => 'Signed',
		SignSigner::DECLINED => 'Declined',
	);

	const HOW = array('drawn' => 'drawn', 'typed' => 'typed', 'uploaded' => 'uploaded as a picture');

	public static function requestStatus(string $status): string {
		return self::REQUEST_STATUS[$status] ?? $status;
	}

	public static function signerStatus(string $status): string {
		return self::SIGNER_STATUS[$status] ?? $status;
	}

	/**
	 * One log entry as a sentence: what happened, with the facts worth
	 * reading. $who is the signer's name when the entry names one.
	 *
	 * @param array<string,string> $detail
	 */
	public static function event(string $kind, array $detail, string $who = ''): string {
		return self::said($kind, $detail, $who) . self::through($detail);
	}

	/** Who was really there, when it was an administrator in the account through Log in as user; else ''. */
	public static function through(array $detail): string {
		return ($detail['administrator'] ?? '') === '' ? ''
			: ' (done by ' . $detail['administrator'] . ', signed in to that account through Log in as user)';
	}

	private static function said(string $kind, array $detail, string $who): string {
		$who = $who !== '' ? $who : 'A signer';
		switch ($kind) {
			case 'created':
				return isset($detail['copied_from']) ? 'Draft copied from request ' . $detail['copied_from'] : 'Draft made from an uploaded PDF';
			case 'sent':
				return 'Sent by ' . ($detail['sender_name'] ?? 'an admin') . (isset($detail['sender_email']) ? ' (' . $detail['sender_email'] . ')' : '');
			case 'only_signer':
				return 'Not sent: ' . ($detail['name'] ?? $who) . (isset($detail['email']) ? ' (' . $detail['email'] . ')' : '') . ' signs it as the only signer';
			case 'invited':
				return $who . ' was emailed a link' . (isset($detail['email']) ? ' at ' . $detail['email'] : '');
			case 'link_opened':
				return $who . ' opened the document';
			case 'consented':
				return $who . ' agreed to sign electronically';
			case 'signed':
				return $who . ' signed' . (isset($detail['how'], self::HOW[$detail['how']]) ? ' (signature ' . self::HOW[$detail['how']] . ')' : '')
					. (!empty($detail['passkey_credential']) ? ', confirmed with their passkey' : '')
					. (array('skipped' => ', without their passkey', 'unavailable' => ', their passkey no longer available')[$detail['passkey'] ?? ''] ?? '');
			case 'declined':
				return $who . ' declined to sign' . (($detail['reason'] ?? '') !== '' ? ': ' . $detail['reason'] : '');
			case 'reminded':
				return 'Reminder sent to ' . ($detail['count'] ?? 'the') . ' ' . (($detail['count'] ?? '') === '1' ? 'signer' : 'signers')
					. (($detail['by'] ?? '') !== '' ? ' by ' . $detail['by'] : '');
			case 'email_changed':
				return $who . '\'s email was changed from ' . ($detail['from'] ?? '?') . ' to ' . ($detail['to'] ?? '?')
					. (($detail['by'] ?? '') !== '' ? ' by ' . $detail['by'] : '');
			case 'voided':
				return 'Cancelled' . (($detail['by'] ?? '') !== '' ? ' by ' . $detail['by'] : '') . (($detail['reason'] ?? '') !== '' ? ': ' . $detail['reason'] : '');
			case 'expired':
				return 'Expired without everyone signing';
			case 'all_signed':
				return 'Everyone has signed';
			case 'completed':
				return 'Finished PDF made and sealed' . (($detail['timestamp_time'] ?? '') !== ''
					? ', timestamped ' . $detail['timestamp_time'] . ' UTC by ' . ($detail['timestamp_by'] ?? 'an outside service') : '');
			case 'finish_failed':
				return 'The finished PDF could not be made' . (($detail['detail'] ?? '') !== '' ? ': ' . $detail['detail'] : '');
			case 'copy_downloaded':
				return $who . ' downloaded the finished PDF';
		}
		return $kind;
	}
}
