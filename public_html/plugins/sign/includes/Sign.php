<?php
/**
 * Sign - what the whole plugin shares: its limits, its settings, who may send,
 * and the words for a site that cannot prepare PDFs.
 *
 * Senders are the site's admins (level 8 and up). A request belongs to the
 * site: every admin sees and acts on every request.
 *
 * See plugins/sign/docs/overview.md.
 *
 * @version 1.3.0 - visitorRefusal(): nobody signs as the person whose account they are only visiting
 * @version 1.2.0 - NOT_FOR
 * @version 1.1.0 - authorizeUpload(), maxUploadBytes() and uploadRestrictions(), named in plugin.json (contract upload_purpose)
 * @version 1.0.0
 */
class Sign {

	/** The origin tag of every file the plugin stores (plugin.json contracts "file_source"). */
	const FILE_SOURCE = 'sign_document';
	/** The upload purpose a sender's PDF arrives under. */
	const UPLOAD_PURPOSE = 'sign_document';
	/** The level a sender needs, and the level a stored document opens for. */
	const SENDER_LEVEL = 8;   // the logic descriptors name the same number: they are read as text

	/** The writer takes 500 pages; the rest is room for the certificate. */
	const MAX_PAGES = 480;
	/** Signers and copy recipients together. */
	const MAX_PEOPLE = 20;
	const MAX_BOXES = 1000;
	/** A signature or initials image, decoded. */
	const MAX_IMAGE_BYTES = 102400;
	const SIGNATURE_SIZE = array(600, 200);
	const INITIALS_SIZE = array(300, 200);
	const MAX_EXPIRE_DAYS = 365;

	/** Said before a document is sent, and before an only signer signs. */
	const NOT_FOR = 'Not for wills, family law papers, court documents, or eviction and foreclosure notices. Some documents must be signed on paper.';

	const STORED_SOURCE_NAME = 'sign-source.pdf';
	const STORED_FINAL_NAME = 'sign-final.pdf';

	public static function active(): bool {
		return (bool)Globalvars::get_instance()->get_setting('sign_active', true, true);
	}

	/** A whole-number setting, or the default when it is unset or below the least allowed. */
	public static function settingInt(string $name, int $default, int $least = 1): int {
		$value = Globalvars::get_instance()->get_setting($name, true, true);
		if ($value === null || $value === '' || !is_numeric($value) || (int)$value < $least) return $default;
		return (int)$value;
	}

	/**
	 * The signed-in admin's user id.
	 *
	 * The level is the session's, never the user row's: a lowered session and a
	 * log-in-as session both answer for what they are now.
	 *
	 * @throws SignRefusal
	 */
	public static function requireSender(): int {
		$session = SessionControl::get_instance();
		$user_id = (int)$session->get_user_id();
		if (!$user_id) throw new SignRefusal('Sign in required.');
		if (!self::active()) throw new SignRefusal('Joinery Sign is turned off on this site.');
		if (!Access::permits(self::SENDER_LEVEL, $session)) throw new SignRefusal('Sending documents for signature needs an admin.');
		return $user_id;
	}

	/**
	 * Why nobody here may sign as account $user_id, or null: a signature is
	 * that person's own, and an administrator in their account through Log in
	 * as user is somebody else.
	 */
	public static function visitorRefusal(int $user_id): ?string {
		return Access::person($user_id) === $user_id ? null
			: 'Only the person whose account this is can sign as them. You are signed in as them through Log in as user.';
	}

	/**
	 * A request by id, live (not in the trash).
	 *
	 * @throws SignRefusal
	 */
	public static function request($id): SignRequest {
		$id = is_numeric($id) ? (int)$id : 0;
		if ($id <= 0 || !SignRequest::check_if_exists($id)) throw new SignRefusal('That request does not exist.');
		$request = new SignRequest($id, true);
		if ($request->get('snr_delete_time')) throw new SignRefusal('That request has been deleted.');
		return $request;
	}

	/** The caller's address, as it is logged. */
	public static function ip(): string {
		// The verified client address: behind a proxy this site trusts, the
		// visitor's own address and not the proxy's.
		return substr((string)SessionControl::get_client_ip(true), 0, 45);
	}

	/** The caller's browser, as it is logged: one line, no control characters, at most 400 characters. */
	public static function agent(): string {
		$agent = mb_scrub((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'UTF-8');
		$agent = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $agent);
		return mb_substr(trim($agent), 0, 400, 'UTF-8');
	}

	/**
	 * Whether this site can prepare, stamp and seal PDFs, and in plain words
	 * what is missing when it cannot.
	 *
	 * @return array{ok:bool, problem:?string}
	 */
	public static function availability(): array {
		$a = PdfWriter::available();
		if (!empty($a['ok']) && !empty($a['sources']) && !empty($a['seal'])) {
			return array('ok' => true, 'problem' => null);
		}
		$reason = trim((string)($a['reason'] ?? ''));
		if ($reason === '' && empty($a['sources'])) $reason = 'an outside PDF cannot be opened here';
		if ($reason === '' && empty($a['seal'])) $reason = 'this site has no sealing identity yet (update_database mints it)';
		return array('ok' => false, 'problem' => 'This site cannot prepare PDFs yet: ' . $reason . '.');
	}

	// ---- What plugin.json names (contract upload_purpose) ----

	/**
	 * May this session open an upload of a document to be signed? Null to
	 * allow, else why not. The level asked is the session's: a lowered or
	 * log-in-as session answers for what it is now.
	 */
	public static function authorizeUpload(int $user_id, array $input): ?string {
		try {
			self::requireSender();
		} catch (SignRefusal $e) {
			return $e->getMessage();
		}
		if (strtolower(pathinfo((string)($input['name'] ?? ''), PATHINFO_EXTENSION)) !== 'pdf') {
			return 'Only a PDF can be sent for signature.';
		}
		return null;
	}

	/** The most bytes a source PDF may be. */
	public static function maxUploadBytes(): int {
		return PdfWriter::MAX_SOURCE_BYTES;
	}

	/**
	 * Not the platform's private flag: a private file opens for its owner at
	 * any level and for staff from 6. With a minimum level and no private
	 * flag, the only test is the session's level.
	 */
	public static function uploadRestrictions(): array {
		return array('fil_private' => false, 'fil_min_permission' => self::SENDER_LEVEL);
	}
}
