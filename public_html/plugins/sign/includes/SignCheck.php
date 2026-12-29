<?php
/**
 * SignCheck - the public page that says whether this site sealed a PDF and
 * whether it has changed since (/sign/check).
 *
 * The file never comes here. The visitor's browser finds the signatures in it,
 * and sends each one's data with the SHA-256 of the bytes it covers, and the
 * SHA-256 of the whole file (assets/js/sign-check.js). PdfSeal::check() says
 * whether this site's key made a signature and whether it is over those bytes.
 *
 * What the browser says about the file is taken as said: it is the visitor's
 * own, and the answer is for them alone. What it cannot do is make a signature
 * this site's key did not make.
 *
 * See plugins/sign/docs/overview.md.
 *
 * @version 1.0.0
 */
class SignCheck {

	/** The most signatures looked at in one file. */
	const MAX_SEALS = 8;
	/** Checks an hour from one network. */
	const LIMIT = 60;

	/** What the check can say, best first. */
	const GENUINE = 'genuine';
	const ADDED   = 'added';
	const CHANGED = 'changed';
	const OTHER   = 'other';
	const NONE    = 'none';

	/** The page's whole address, as the certificate prints it. */
	public static function address(): string {
		return (string)LibraryFunctions::get_absolute_url('/sign/check');
	}

	/**
	 * @param string $file_sha256 the whole file's SHA-256, hex
	 * @param array $seals each: cms (base64), sha256 (hex, of the bytes it covers), whole (whether that is
	 *                     every byte of the file but the signature itself)
	 * @return array{result:string, title:string, message:string, facts:array<int, array{label:string, value:string}>}
	 * @throws SignRefusal
	 */
	public static function answer(string $file_sha256, array $seals): array {
		$state = RequestLogger::attempt_limit_state('sign_check', self::LIMIT, 3600);
		if (!$state['allowed']) {
			throw new SignRefusal('Too many documents were checked from ' . lcfirst(RequestLogger::attempt_unit_label()) . '. Try again in '
				. max(1, (int)ceil($state['retry_after'] / 60)) . ' minutes.');
		}

		$result = $seals ? self::OTHER : self::NONE;
		$found = null;
		$order = array(self::GENUINE, self::ADDED, self::CHANGED, self::OTHER, self::NONE);
		foreach (array_slice(array_values($seals), 0, self::MAX_SEALS) as $seal) {
			if (!is_array($seal)) continue;
			$cms = base64_decode((string)($seal['cms'] ?? ''), true);
			if (!is_string($cms) || $cms === '') continue;
			$checked = PdfSeal::check($cms, (string)($seal['sha256'] ?? ''));
			if (!$checked['ours']) continue;
			$one = !$checked['holds'] ? self::CHANGED : (!empty($seal['whole']) ? self::GENUINE : self::ADDED);
			if (array_search($one, $order, true) < array_search($result, $order, true)) {
				$result = $one;
				$found = $checked;
			}
		}
		RequestLogger::log('sign_check', 'check', true, array('note' => $result));

		return array('result' => $result) + self::words($result) + array(
			'facts' => in_array($result, array(self::GENUINE, self::ADDED), true) ? self::facts($found, $file_sha256) : array());
	}

	/** @return array{title:string, message:string} */
	private static function words(string $result): array {
		$host = SignPasskey::host();
		switch ($result) {
			case self::GENUINE:
				return array('title' => 'Genuine and unchanged',
					'message' => $host . ' sealed this document, and nothing in it has changed since.');
			case self::ADDED:
				return array('title' => 'Something was added after the seal',
					'message' => $host . ' sealed this document, and that part is unchanged. But something was added to the file afterwards, such as a note, '
						. 'a page or another signature, and the seal does not cover it. Ask whoever sent it for the original.');
			case self::CHANGED:
				return array('title' => 'Changed since it was sealed',
					'message' => 'This file carries the seal of ' . $host . ', but it is not the document that was sealed. Do not rely on it. Ask whoever sent it for the original.');
			case self::OTHER:
				return array('title' => 'Not sealed by this site',
					'message' => 'This file carries a signature, but ' . $host . ' did not make it. A PDF reader can show you whose it is.');
		}
		return array('title' => 'No seal found',
			'message' => 'Every document finished on ' . $host . ' carries its seal, and this file has none. Either it was not finished here, or the seal was lost '
				. 'because the file was printed, scanned or saved again by another program. Ask whoever sent it for the original.');
	}

	/** @return array<int, array{label:string, value:string}> */
	private static function facts(array $found, string $file_sha256): array {
		$facts = array();
		$stamp = $found['timestamp'];
		$facts[] = array('label' => 'Time, by an outside clock',
			'value' => $stamp !== null ? $stamp['time'] . ' UTC, by ' . $stamp['by'] : 'None in this seal');
		$request = self::onRecord($file_sha256);
		if ($request !== null) {
			$facts[] = array('label' => 'On record here as', 'value' => 'Request ' . (int)$request->key . ', completed '
				. substr((string)$request->get('snr_completed_time'), 0, 19) . ' UTC');
		}
		$facts[] = array('label' => 'Seal certificate (SHA-256)', 'value' => (string)$found['fingerprint']);
		return $facts;
	}

	/** The finished request whose PDF is this very file, or null. Whoever has the file has everything said of it. */
	private static function onRecord(string $file_sha256): ?SignRequest {
		if (!preg_match('/^[0-9a-f]{64}$/', $file_sha256)) return null;
		return (new MultiSignRequest(array('snr_final_sha256' => $file_sha256, 'snr_status' => SignRequest::COMPLETED, 'deleted' => false)))->first();
	}
}
