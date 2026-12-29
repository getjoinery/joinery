<?php
/**
 * SignRequests - what an admin does to a request: make one from an uploaded
 * PDF, lay it out, send it, and act on it afterwards.
 *
 * Every method here is called by an admin's action (SignAction::sender()),
 * which has already checked the session's level; each save is checked again
 * by its model.
 *
 * A draft marked "I am the only signer" is never sent; SignAlone signs it.
 *
 * @version 1.3.0 - the only signer's passkey tick
 * @version 1.2.0 - the only-signer mark; layoutProblems()
 */
class SignRequests {

	/**
	 * Make a draft from a PDF that arrived over the chunked upload.
	 *
	 * The upload is read once, normalized (PdfWriter::normalize()), and the
	 * normalized copy is what is stored: only that copy is ever shown or
	 * stamped, so what signers see is what gets stamped. The upload itself goes
	 * to the trash whatever the answer was, and the task removes it for good.
	 *
	 * @throws SignRefusal with words the admin can act on
	 */
	public static function createFromUpload(int $file_id, int $user_id, string $title = ''): SignRequest {
		$upload = self::claimUpload($file_id, $user_id);
		try {
			$bytes = $upload->read_bytes();
			if (!is_string($bytes) || $bytes === '') throw new SignRefusal('That upload could not be read. Upload it again.');
			if ($title === '') {
				$title = (string)preg_replace('/\.pdf$/i', '', (string)$upload->get('fil_title'));
			}
			$title = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($title, 'UTF-8'))), 0, 200, 'UTF-8');
			if ($title === '') $title = 'Document';
			$upload_sha = hash('sha256', $bytes);

			$normalized = PdfWriter::normalize($bytes);
			unset($bytes);
			self::refuseUnlessOk($normalized);
			$described = PdfWriter::describe((string)$normalized['bytes']);
			self::refuseUnlessOk($described);
			$pages = array_values((array)$described['pages']);
			if (!count($pages)) throw new SignRefusal('This PDF could not be read: it has no pages.');
			if (count($pages) > Sign::MAX_PAGES) {
				throw new SignRefusal('This PDF has ' . count($pages) . ' pages. The most that can be sent is ' . Sign::MAX_PAGES . '.');
			}
			$warnings = array_values(array_intersect((array)$normalized['warnings'],
				array(PdfWriter::WARN_RESTRICTIONS_REMOVED, PdfWriter::WARN_SIGNATURE_REMOVED)));

			$source = File::createFromBytes((string)$normalized['bytes'], Sign::STORED_SOURCE_NAME, 'application/pdf', $user_id, array(
				'fil_source' => Sign::FILE_SOURCE,
				'fil_private' => false,
				'fil_min_permission' => Sign::SENDER_LEVEL,
			));
			unset($normalized);
		} finally {
			$upload->soft_delete();
		}

		return DbConnector::transaction(function () use ($source, $user_id, $title, $upload_sha, $pages, $warnings) {
			$request = new SignRequest(NULL);
			$request->set('snr_usr_user_id', $user_id);
			$request->set('snr_title', $title);
			$request->set('snr_status', SignRequest::DRAFT);
			$request->set('snr_fil_file_id_source', (int)$source->key);
			$request->set('snr_upload_sha256', $upload_sha);
			$request->set('snr_pages', $pages);
			$request->set('snr_upload_warnings', $warnings);
			$request->set('snr_expire_days', min(Sign::MAX_EXPIRE_DAYS, Sign::settingInt('sign_default_expire_days', 30)));
			$request->set('snr_remind_days', Sign::settingInt('sign_default_remind_days', 3, 0));
			$request->save();
			$request->load();
			SignLog::append((int)$request->key, null, 'created', array(
				'pages' => count($pages),
				'upload_sha256' => $upload_sha,
				'user_id' => $user_id,
				'warnings' => implode(',', $warnings),
			));
			return $request;
		});
	}

	/**
	 * The caller's own upload for this plugin, not in the trash, that no
	 * request points at. Anything else is "no longer available": an id that
	 * belongs to someone else, or one a request already holds, is how a stray
	 * file would end up in a request it was never meant for.
	 */
	private static function claimUpload(int $file_id, int $user_id): File {
		$gone = 'That upload is no longer available. Upload the PDF again.';
		if ($file_id <= 0 || !File::check_if_exists($file_id)) throw new SignRefusal($gone);
		$file = new File($file_id, true);
		if ((int)$file->get('fil_usr_user_id') !== $user_id
			|| $file->get('fil_source') !== Sign::FILE_SOURCE
			|| $file->get('fil_delete_time')) {
			throw new SignRefusal($gone);
		}
		$q = DbConnector::get_instance()->get_db_link()->prepare(
			'SELECT 1 FROM snr_sign_requests WHERE snr_fil_file_id_source = ? OR snr_fil_file_id_final = ? LIMIT 1');
		$q->execute(array($file_id, $file_id));
		if ($q->fetchColumn() !== false) throw new SignRefusal($gone);
		return $file;
	}

	/** Turn a PdfWriter answer that is not `ok` into words for the admin. */
	private static function refuseUnlessOk(array $answer): void {
		$detail = trim((string)($answer['detail'] ?? ''));
		switch ((string)($answer['status'] ?? '')) {
			case PdfWriter::OK:
				return;
			case PdfWriter::SECURED:
				throw new SignRefusal('This PDF needs a password to open. Save a copy without the password and upload that.');
			case PdfWriter::TOO_LARGE:
				throw new SignRefusal('This PDF is too large to send' . ($detail !== '' ? ' (' . $detail . ')' : '') . '. The limits are 15 MB and ' . Sign::MAX_PAGES . ' pages.');
			case PdfWriter::UNAVAILABLE:
				throw new SignRefusal('This site cannot prepare PDFs yet' . ($detail !== '' ? ': ' . $detail : '') . '.');
			default:
				throw new SignRefusal('This PDF could not be read' . ($detail !== '' ? ' (' . $detail . ')' : '') . '.');
		}
	}

	// ------------------------------------------------------------------
	// The editor
	// ------------------------------------------------------------------

	/** @return SignField[] a request's boxes, by page then position */
	public static function fields(int $request_id): array {
		$all = new MultiSignField(array('snf_snr_sign_request_id' => $request_id),
			array('snf_page' => 'ASC', 'snf_y' => 'ASC', 'snf_x' => 'ASC', 'snf_sign_field_id' => 'ASC'));
		$out = array();
		foreach ($all as $field) $out[] = $field;
		return $out;
	}

	/**
	 * A request as the admin pages need it: its options, people and boxes.
	 * No signature image and no token is in it.
	 */
	public static function state(SignRequest $request): array {
		$id = (int)$request->key;
		$signers = array();
		foreach (SignTurns::signers($id, true) as $signer) {
			$signers[] = array(
				'key'    => (string)$signer->key,
				'role'   => (string)$signer->get('sns_role'),
				'name'   => (string)$signer->get('sns_name'),
				'email'  => (string)$signer->get('sns_email'),
				'order'  => (int)$signer->get('sns_order'),
				'status' => (string)$signer->get('sns_status'),
				'passkey' => (bool)$signer->get('sns_passkey_required'),
			);
		}
		$fields = array();
		foreach (self::fields($id) as $field) {
			$fields[] = array(
				'key'      => (string)$field->key,
				'signer'   => (string)$field->get('snf_sns_sign_signer_id'),
				'kind'     => (string)$field->get('snf_kind'),
				'page'     => (int)$field->get('snf_page'),
				'x'        => (float)$field->get('snf_x'),
				'y'        => (float)$field->get('snf_y'),
				'w'        => (float)$field->get('snf_w'),
				'h'        => (float)$field->get('snf_h'),
				'required' => (bool)$field->get('snf_required'),
				'label'    => (string)$field->get('snf_label'),
				'size'     => (int)$field->get('snf_size'),
			);
		}
		$warnings = array();
		foreach ($request->uploadWarnings() as $warning) $warnings[] = self::warningWords($warning);
		return array(
			'id'          => $id,
			'status'      => $request->status(),
			'title'       => (string)$request->get('snr_title'),
			'message'     => (string)$request->get('snr_message'),
			'in_order'    => (bool)$request->get('snr_in_order'),
			'only_signer' => $request->onlySigner(),
			'expire_days' => (int)$request->get('snr_expire_days'),
			'remind_days' => (int)$request->get('snr_remind_days'),
			'pages'       => $request->pages(),
			'warnings'    => $warnings,
			'signers'     => $signers,
			'fields'      => $fields,
		);
	}

	/**
	 * Save the editor's whole layout onto a draft.
	 *
	 * The browser sends everything it shows; rows it no longer shows are taken
	 * off the draft. A person or box the browser made carries a key of its own
	 * choosing (anything that is not a row's id), and the answer is the state
	 * with real ids, plus `keys` and `field_keys`: the row id each of the
	 * browser's signer and box keys became.
	 *
	 * On a draft marked for an only signer, that signer is the admin saving
	 * it, by their account: of the people the browser sent only the first
	 * one's passkey tick is read, which holds when the admin has a passkey,
	 * and every box is theirs.
	 *
	 * @param int $user_id the admin saving it
	 * @throws SignRefusal
	 */
	public static function save(SignRequest $request, array $input, int $user_id): array {
		$people = array_values(array_filter((array)($input['signers'] ?? array()), 'is_array'));
		$boxes = array_values(array_filter((array)($input['fields'] ?? array()), 'is_array'));
		if (count($people) > Sign::MAX_PEOPLE) throw new SignRefusal('A request has at most ' . Sign::MAX_PEOPLE . ' signers and copy recipients together.');
		if (count($boxes) > Sign::MAX_BOXES) throw new SignRefusal('A request has at most ' . number_format(Sign::MAX_BOXES) . ' boxes.');
		$id = (int)$request->key;

		return DbConnector::transaction(function ($db) use ($id, $input, $people, $boxes, $user_id) {
			$request = self::lockDraft($db, $id);
			$pages = $request->pages();

			if (array_key_exists('title', $input)) {
				$title = self::line((string)$input['title'], 200);
				$request->set('snr_title', $title !== '' ? $title : 'Document');
			}
			if (array_key_exists('message', $input)) {
				$request->set('snr_message', mb_substr(trim(mb_scrub((string)$input['message'], 'UTF-8')), 0, 2000, 'UTF-8'));
			}
			if (array_key_exists('in_order', $input)) $request->set('snr_in_order', !empty($input['in_order']));
			if (array_key_exists('expire_days', $input)) {
				$request->set('snr_expire_days', max(1, min(Sign::MAX_EXPIRE_DAYS, (int)$input['expire_days'])));
			}
			if (array_key_exists('remind_days', $input)) {
				$request->set('snr_remind_days', max(0, min(Sign::MAX_EXPIRE_DAYS, (int)$input['remind_days'])));
			}
			if (array_key_exists('only_signer', $input)) $request->set('snr_only_signer', !empty($input['only_signer']));
			if ($request->has_unsaved_changes()) $request->save();

			if ($request->onlySigner()) {
				$me = array(
					'key'     => (string)($people[0]['key'] ?? 'me'),
					'role'    => SignSigner::ROLE_SIGNER,
					'order'   => 1,
					'passkey' => !empty($people[0]['passkey']) && SignPasskey::usable($user_id),
				) + SignAlone::identity($user_id);
				$people = array($me);
				foreach ($boxes as $n => $unused) $boxes[$n]['signer'] = $me['key'];
			}

			// People first: a box names its signer.
			$have = array();
			foreach (SignTurns::signers($id, true) as $signer) $have[(string)$signer->key] = $signer;
			$ids = array();    // the browser's key => the row's id
			$kept = array();
			foreach ($people as $n => $person) {
				$key = (string)($person['key'] ?? '');
				$signer = $have[$key] ?? null;
				if ($signer === null) {
					$signer = new SignSigner(NULL);
					$signer->set('sns_snr_sign_request_id', $id);
				}
				$role = ($person['role'] ?? '') === SignSigner::ROLE_COPY ? SignSigner::ROLE_COPY : SignSigner::ROLE_SIGNER;
				self::setIfChanged($signer, array(
					'sns_role'  => $role,
					'sns_name'  => self::line((string)($person['name'] ?? ''), 120),
					'sns_email' => mb_substr(strtolower(trim(mb_scrub((string)($person['email'] ?? ''), 'UTF-8'))), 0, 254, 'UTF-8'),
					'sns_order' => max(1, min(Sign::MAX_PEOPLE, (int)($person['order'] ?? 1))),
					'sns_passkey_required' => $role === SignSigner::ROLE_SIGNER && !empty($person['passkey']),
				));
				if ($signer->key === NULL || $signer->has_unsaved_changes()) $signer->save();
				$ids[$key !== '' ? $key : 'n' . $n] = (int)$signer->key;
				$kept[(int)$signer->key] = $role;
			}

			$have_boxes = array();
			foreach (self::fields($id) as $field) $have_boxes[(string)$field->key] = $field;
			$kept_boxes = array();
			$box_ids = array();
			foreach ($boxes as $n => $box) {
				$signer_id = $ids[(string)($box['signer'] ?? '')] ?? 0;
				// A box belongs to a signer of this request; a copy recipient fills nothing.
				if (!$signer_id || ($kept[$signer_id] ?? '') !== SignSigner::ROLE_SIGNER) continue;
				$field = $have_boxes[(string)($box['key'] ?? '')] ?? null;
				if ($field === null) {
					$field = new SignField(NULL);
					$field->set('snf_snr_sign_request_id', $id);
				}
				self::setIfChanged($field, array('snf_sns_sign_signer_id' => $signer_id) + self::boxColumns($box, $pages));
				if ($field->key === NULL || $field->has_unsaved_changes()) $field->save();
				$kept_boxes[(int)$field->key] = true;
				$box_key = (string)($box['key'] ?? '');
				$box_ids[$box_key !== '' ? $box_key : 'n' . $n] = (int)$field->key;
			}

			// What the browser no longer shows comes off the draft. Boxes first:
			// a signer's own delete takes its boxes with it.
			foreach ($have_boxes as $field) {
				if (!isset($kept_boxes[(int)$field->key])) $field->permanent_delete();
			}
			foreach ($have as $signer) {
				if (!isset($kept[(int)$signer->key])) $signer->permanent_delete();
			}

			$request->load();
			return self::state($request) + array('keys' => array_map('strval', $ids), 'field_keys' => array_map('strval', $box_ids));
		});
	}

	/** The request, locked for this transaction, refused unless it is a live draft. */
	private static function lockDraft(PDO $db, int $id): SignRequest {
		$request = self::lock($db, $id);
		if ($request->status() !== SignRequest::DRAFT) {
			throw new SignRefusal('This request has been sent and can no longer be changed. Copy it as a new draft to change it.');
		}
		return $request;
	}

	/**
	 * Lock a request's row for the caller's transaction and read it as it is
	 * now. Everything that moves a request's status goes through here, so two
	 * acts at the same moment happen one after the other, each seeing the
	 * other's result.
	 *
	 * @throws SignRefusal when it does not exist or is in the trash
	 */
	public static function lock(PDO $db, int $id): SignRequest {
		$q = $db->prepare('SELECT snr_sign_request_id FROM snr_sign_requests WHERE snr_sign_request_id = ? FOR UPDATE');
		$q->execute(array($id));
		if ($q->fetchColumn() === false) throw new SignRefusal('That request does not exist.');
		$request = new SignRequest($id, true);
		if ($request->get('snr_delete_time')) throw new SignRefusal('That request has been deleted.');
		return $request;
	}

	/** One line of text: no control characters, trimmed, cut to a length. */
	public static function line(string $text, int $max): string {
		$text = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_scrub($text, 'UTF-8'));
		return mb_substr(trim($text), 0, $max, 'UTF-8');
	}

	/** Set only the columns whose value differs, so an unchanged row is not written. */
	private static function setIfChanged(SystemBase $row, array $values): void {
		foreach ($values as $column => $value) {
			$now = $row->key === NULL ? null : $row->get($column);
			if (is_bool($value)) {
				$same = $now !== null && (bool)$now === $value && $row->key !== NULL;
			} elseif (is_float($value)) {
				$same = $now !== null && abs((float)$now - $value) < 0.005;
			} else {
				$same = $now !== null && (string)$now === (string)$value;
			}
			if (!$same) $row->set($column, $value);
		}
	}

	/**
	 * A box's columns from what the browser sent, made to fit: a known kind,
	 * a real page, inside the page, the shape its kind is drawn in.
	 *
	 * Signature boxes are 3:1 and initials boxes 3:2, the shapes the signing
	 * page draws, so nothing on the server reads an image's size to place it.
	 */
	private static function boxColumns(array $box, array $pages): array {
		$kind = in_array($box['kind'] ?? '', SignField::KINDS, true) ? (string)$box['kind'] : SignField::TEXT;
		$page = max(1, min(max(1, count($pages)), (int)($box['page'] ?? 1)));
		$pw = (float)($pages[$page - 1]['width'] ?? 612);
		$ph = (float)($pages[$page - 1]['height'] ?? 792);
		$w = max(12.0, min($pw, (float)($box['w'] ?? 0)));
		$h = max(10.0, min($ph, (float)($box['h'] ?? 0)));
		if ($kind === SignField::SIGNATURE) {
			$w = max(60.0, $w);
			$h = $w / 3;
		} elseif ($kind === SignField::INITIALS) {
			$w = max(30.0, $w);
			$h = $w / 1.5;
		} elseif ($kind === SignField::CHECKBOX) {
			$w = $h = max(10.0, min($w, $h, 40.0));
		}
		if ($h > $ph) { $h = $ph; $w = $kind === SignField::SIGNATURE ? $h * 3 : ($kind === SignField::INITIALS ? $h * 1.5 : $w); }
		$x = max(0.0, min($pw - $w, (float)($box['x'] ?? 0)));
		$y = max(0.0, min($ph - $h, (float)($box['y'] ?? 0)));
		$image = in_array($kind, array(SignField::SIGNATURE, SignField::INITIALS), true);
		return array(
			'snf_kind'     => $kind,
			'snf_page'     => $page,
			'snf_x'        => round($x, 2),
			'snf_y'        => round($y, 2),
			'snf_w'        => round($w, 2),
			'snf_h'        => round($h, 2),
			'snf_required' => $image ? true : !empty($box['required']),
			'snf_label'    => self::line((string)($box['label'] ?? ''), 80),
			'snf_size'     => max(SignField::SIZE_MIN, min(SignField::SIZE_MAX, (int)($box['size'] ?? SignField::SIZE_DEFAULT))),
		);
	}

	// ------------------------------------------------------------------
	// Sending
	// ------------------------------------------------------------------

	/**
	 * What is wrong with the document's pages and boxes, whoever signs it:
	 * past a limit, or a box that is not inside its page.
	 *
	 * @param SignField[] $fields
	 * @return string[]
	 */
	public static function layoutProblems(SignRequest $request, array $fields): array {
		$problems = array();
		$pages = $request->pages();
		if (count($fields) > Sign::MAX_BOXES) $problems[] = 'There are more than ' . number_format(Sign::MAX_BOXES) . ' boxes.';
		if (count($pages) < 1 || count($pages) > Sign::MAX_PAGES) $problems[] = 'The document has ' . count($pages) . ' pages; the most is ' . Sign::MAX_PAGES . '.';
		foreach ($fields as $field) {
			$page = (int)$field->get('snf_page');
			$size = $pages[$page - 1] ?? null;
			$x = (float)$field->get('snf_x'); $y = (float)$field->get('snf_y');
			$w = (float)$field->get('snf_w'); $h = (float)$field->get('snf_h');
			if ($size === null || $w <= 0 || $h <= 0 || $x < 0 || $y < 0
				|| $x + $w > (float)$size['width'] + 0.01 || $y + $h > (float)$size['height'] + 0.01) {
				$problems[] = 'A box on page ' . $page . ' is not inside its page. Move it or remove it.';
				break;
			}
		}
		return $problems;
	}

	/**
	 * What stops a draft being sent, and what the sender should know first.
	 *
	 * @return array{problems: string[], notes: string[]}
	 */
	public static function sendCheck(SignRequest $request): array {
		$problems = array();
		$notes = array();
		$available = Sign::availability();
		if (!$available['ok']) $problems[] = (string)$available['problem'];
		$blocker = EmailSender::transactionalSendBlocker();
		if ($blocker !== null) $problems[] = 'This site cannot send email, so invitations would not go out: ' . $blocker;

		if (trim((string)Globalvars::get_instance()->get_setting('sign_disclosure', true, true)) === '') {
			$problems[] = 'The consent text is empty. Set it in the Joinery Sign settings: a signer must be shown what they agree to.';
		}

		$id = (int)$request->key;
		$people = SignTurns::signers($id, true);
		$fields = self::fields($id);
		if (count($people) > Sign::MAX_PEOPLE) $problems[] = 'There are more than ' . Sign::MAX_PEOPLE . ' signers and copy recipients.';
		$problems = array_merge($problems, self::layoutProblems($request, $fields));

		$signature_boxes = array();
		foreach ($fields as $field) {
			if ($field->get('snf_kind') === SignField::SIGNATURE) $signature_boxes[(int)$field->get('snf_sns_sign_signer_id')] = true;
		}

		$emails = array();
		$signers = 0;
		$names = array();
		foreach ($people as $person) {
			$name = trim((string)$person->get('sns_name'));
			$email = strtolower(trim((string)$person->get('sns_email')));
			$who = $name !== '' ? $name : ($email !== '' ? $email : 'A person with no name');
			if ($name === '') $problems[] = $who . ' needs a name.';
			if ($email === '' || !LibraryFunctions::IsValidEmail($email)) {
				$problems[] = $who . ' needs a valid email address.';
			} elseif (isset($emails[$email])) {
				$problems[] = $email . ' is listed twice. Each person is listed once.';
			}
			$emails[$email] = true;
			if ($person->isSigner()) {
				$signers++;
				if (empty($signature_boxes[(int)$person->key])) $problems[] = $who . ' has no signature box. Place one, or make them a copy recipient.';
				if ($person->needsPasskey() && $email !== '') {
					$why = SignPasskey::accountProblem($email, $who);
					if ($why !== null) $problems[] = $why . ' Untick Confirm with a passkey, or ask them to add one.';
				}
			}
			if ($name !== '') $names[] = $name;
		}
		if ($signers === 0) $problems[] = 'Add at least one signer.';

		// Characters the PDF fonts lack: allowed, and the sender is told.
		if (!$problems && $names) {
			$marks = array();
			foreach (array_merge($names, array((string)$request->get('snr_title'))) as $n => $text) {
				$marks[] = array('page' => 1, 'kind' => 'text', 'text' => $text, 'x' => 36, 'y' => 30 + 12 * $n, 'size' => 8);
			}
			$proof = PdfWriter::compose(array('pages' => array(array('blank' => array(612, 792))), 'marks' => $marks));
			if ($proof['status'] === PdfWriter::OK && (string)$proof['replaced'] !== '') {
				$notes[] = 'These characters cannot be printed on the certificate and will show as ?: ' . $proof['replaced'];
			}
		}
		return array('problems' => array_values(array_unique($problems)), 'notes' => $notes);
	}

	/**
	 * Send a draft: freeze it, and invite whoever's turn is first. There is no
	 * editing after this.
	 *
	 * @throws SignRefusal naming what stops it
	 */
	public static function send(SignRequest $request, int $user_id): SignRequest {
		$id = (int)$request->key;
		$session = SessionControl::get_instance();
		$zone = LibraryFunctions::time_zone_name($session->get_timezone('UTC')) ?: 'UTC';
		$sender = new User($user_id, true);

		$due = DbConnector::transaction(function ($db) use ($id, $user_id, $zone, $sender) {
			$request = self::lockDraft($db, $id);
			if ($request->onlySigner()) throw new SignRefusal('You are the only signer, so there is nobody to send this to. Sign it, or untick "I am the only signer".');
			$check = self::sendCheck($request);
			if ($check['problems']) throw new SignRefusal(implode(' ', $check['problems']));

			$source = new File((int)$request->get('snr_fil_file_id_source'), true);
			$bytes = $source->read_bytes();
			if (!is_string($bytes) || $bytes === '') throw new SignRefusal('The document could not be read from storage. Try again.');
			$fingerprint = hash('sha256', $bytes);
			unset($bytes);

			$now = time();
			$days = max(1, min(Sign::MAX_EXPIRE_DAYS, (int)$request->get('snr_expire_days')));
			$request->set('snr_status', SignRequest::SENT);
			$request->set('snr_usr_user_id', $user_id);
			$request->set('snr_source_sha256', $fingerprint);
			$request->set('snr_disclosure', (string)Globalvars::get_instance()->get_setting('sign_disclosure', true, true));
			$request->set('snr_timezone', $zone);
			$request->set('snr_sent_time', gmdate('Y-m-d H:i:s', $now));
			$request->set('snr_expires_time', gmdate('Y-m-d H:i:s', $now + $days * 86400));
			$request->set('snr_last_remind_time', gmdate('Y-m-d H:i:s', $now));
			$request->save();
			// A passkey signer is bound to the account their email belongs to now.
			foreach (SignTurns::signers($id, true) as $person) {
				if (!$person->needsPasskey()) continue;
				$account = SignPasskey::accountFor((string)$person->get('sns_email'));
				if ($account === null) throw new SignRefusal((string)$person->get('sns_name') . ' has no account on this site.');
				$person->set('sns_usr_user_id', (int)$account->key);
				$person->save();
			}
			SignLog::append($id, null, 'sent', array(
				'pages'         => count($request->pages()),
				'sender_email'  => (string)$sender->get('usr_email'),
				'sender_name'   => SignPeople::name($user_id),
				'source_sha256' => $fingerprint,
				'user_id'       => $user_id,
			));
			return SignTurns::inviteDue($request);
		});

		$request->load();
		SignMail::invitations($request, $due);
		SignalBus::dispatch('sign.sent', self::signal($request) + array('source_user_id' => $user_id));
		return $request;
	}

	// ------------------------------------------------------------------
	// After sending
	// ------------------------------------------------------------------

	/**
	 * Email a fresh link to everyone whose turn it is and who has had fewer
	 * than five reminders. One log entry per run, not one per signer.
	 *
	 * @param ?int $user_id the admin who asked, or null for the task
	 * @return int how many people were reminded
	 * @throws SignRefusal (an admin's run only) when nobody can be reminded now
	 */
	public static function remind(SignRequest $request, ?int $user_id): int {
		$id = (int)$request->key;
		$by = $user_id !== null ? SignPeople::name($user_id) : '';
		$due = DbConnector::transaction(function ($db) use ($id, $user_id, $by) {
			$request = self::lock($db, $id);
			if ($request->status() !== SignRequest::SENT) throw new SignRefusal('Only a request that is out for signature can be reminded.');
			if ($user_id !== null) {
				// An admin's reminder: at most one an hour per request.
				$q = $db->prepare("SELECT MAX(sne_time) FROM sne_sign_events WHERE sne_snr_sign_request_id = ? AND sne_kind = 'reminded'");
				$q->execute(array($id));
				$last = $q->fetchColumn();
				if ($last && strtotime($last . ' UTC') > time() - 3600) {
					throw new SignRefusal('A reminder went out less than an hour ago. Try again later.');
				}
			}
			$out = array();
			foreach (SignTurns::current($request) as $signer) {
				if (!in_array($signer->get('sns_status'), array(SignSigner::INVITED, SignSigner::VIEWED), true)) continue;
				if ((int)$signer->get('sns_remind_count') >= SignSigner::MAX_REMINDERS) continue;
				$minted = SignLink::mint($signer);
				$signer->set('sns_remind_count', (int)$signer->get('sns_remind_count') + 1);
				$signer->save();
				$out[] = array('signer' => $signer, 'token' => $minted['token']);
			}
			if (!$out) {
				if ($user_id !== null) throw new SignRefusal('Everyone whose turn it is has already had ' . SignSigner::MAX_REMINDERS . ' reminders.');
				return $out;
			}
			$request->set('snr_last_remind_time', gmdate('Y-m-d H:i:s'));
			$request->save();
			SignLog::append($id, null, 'reminded', array('by' => $by, 'count' => count($out), 'user_id' => $user_id), $user_id !== null);
			return $out;
		});
		$request->load();
		foreach ($due as $one) SignMail::invitation($request, $one['signer'], $one['token'], true);
		return count($due);
	}

	/**
	 * Correct the email of a signer who has not signed: their links stop
	 * working (and with them any consent given), "opened" is cleared, and the
	 * new address is invited when it is their turn. Old and new are logged.
	 */
	public static function correctEmail(SignRequest $request, int $signer_id, string $email, int $user_id): void {
		$email = mb_substr(strtolower(trim(mb_scrub($email, 'UTF-8'))), 0, 254, 'UTF-8');
		if ($email === '' || !LibraryFunctions::IsValidEmail($email)) throw new SignRefusal('That is not a valid email address.');
		$id = (int)$request->key;
		$due = DbConnector::transaction(function ($db) use ($id, $signer_id, $email, $user_id) {
			$request = self::lock($db, $id);
			if ($request->status() !== SignRequest::SENT) throw new SignRefusal('An email can only be corrected while the request is out for signature.');
			$signer = null;
			foreach (SignTurns::signers($id, true) as $person) {
				if ((int)$person->key === $signer_id) {
					$signer = $person;
				} elseif (strtolower((string)$person->get('sns_email')) === $email) {
					throw new SignRefusal($email . ' is already on this request.');
				}
			}
			if ($signer === null || !$signer->isSigner()) throw new SignRefusal('That signer is not on this request.');
			if ($signer->get('sns_status') === SignSigner::SIGNED) throw new SignRefusal('That signer has already signed.');
			$old = (string)$signer->get('sns_email');
			if ($old === $email) throw new SignRefusal('That is the address already on the request.');
			if ($signer->needsPasskey()) {
				$why = SignPasskey::accountProblem($email, $email);
				if ($why !== null) throw new SignRefusal($why . ' This signer confirms with a passkey.');
				$signer->set('sns_usr_user_id', (int)SignPasskey::accountFor($email)->key);
			}

			$now = gmdate('Y-m-d H:i:s');
			$db->prepare('UPDATE snl_sign_links SET snl_revoked_time = ? WHERE snl_sns_sign_signer_id = ? AND snl_revoked_time IS NULL')
				->execute(array($now, $signer_id));
			$signer->set('sns_email', $email);
			$signer->set('sns_status', SignSigner::WAITING);
			$signer->set('sns_viewed_time', null);
			$signer->set('sns_invited_time', null);
			$signer->save();
			SignLog::append($id, $signer_id, 'email_changed', array('by' => SignPeople::name($user_id), 'from' => $old, 'to' => $email, 'user_id' => $user_id));
			return SignTurns::inviteDue($request);
		});
		$request->load();
		SignMail::invitations($request, $due);
	}

	/** Cancel a request that is out for signature, with a reason. Signing stops; everyone who was invited is told. */
	public static function void(SignRequest $request, string $reason, int $user_id): void {
		$reason = mb_substr(trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', mb_scrub($reason, 'UTF-8'))), 0, 1000, 'UTF-8');
		$id = (int)$request->key;
		DbConnector::transaction(function ($db) use ($id, $reason, $user_id) {
			$request = self::lock($db, $id);
			if ($request->status() !== SignRequest::SENT) throw new SignRefusal('Only a request that is out for signature can be cancelled.');
			$request->set('snr_status', SignRequest::VOIDED);
			$request->save();
			SignLog::append($id, null, 'voided', array('by' => SignPeople::name($user_id), 'reason' => $reason, 'user_id' => $user_id));
		});
		$request->load();
		SignMail::voided($request, $reason);
		SignalBus::dispatch('sign.voided', self::signal($request) + array('source_user_id' => $user_id));
	}

	/**
	 * "Sign it myself": when a signer's email is the signed-in admin's own and
	 * it is their turn, make them a link. The address it opens is the signer's
	 * page, where they sign like anyone else.
	 *
	 * @return string the link's address
	 */
	public static function linkForMyself(SignRequest $request, int $signer_id, int $user_id): string {
		$id = (int)$request->key;
		$mine = strtolower(trim((string)(new User($user_id, true))->get('usr_email')));
		return DbConnector::transaction(function ($db) use ($id, $signer_id, $mine) {
			$request = self::lock($db, $id);
			if ($request->status() !== SignRequest::SENT) throw new SignRefusal('This request is not out for signature.');
			if (!SignSigner::check_if_exists($signer_id)) throw new SignRefusal('That signer is not on this request.');
			$signer = new SignSigner($signer_id, true);
			if ((int)$signer->get('sns_snr_sign_request_id') !== $id || !$signer->isSigner()
				|| $mine === '' || strtolower((string)$signer->get('sns_email')) !== $mine) {
				throw new SignRefusal('You can only sign as a signer whose email address is your own.');
			}
			if ($signer->get('sns_status') === SignSigner::SIGNED) throw new SignRefusal('You have already signed this.');
			if (!SignTurns::isTurn($request, $signer)) throw new SignRefusal('It is not your turn to sign yet.');
			$minted = SignLink::mint($signer);
			return SignMail::linkUrl($minted['token']);
		});
	}

	/** Let the task try again to make the finished PDF of a request that used up its tries. */
	public static function retryFinish(SignRequest $request): void {
		$id = (int)$request->key;
		DbConnector::transaction(function ($db) use ($id) {
			$request = self::lock($db, $id);
			if ($request->status() !== SignRequest::FINISHING) throw new SignRefusal('This request is not waiting for its finished PDF.');
			$request->set('snr_finish_attempts', 0);
			$request->set('snr_finish_after_time', gmdate('Y-m-d H:i:s'));
			$request->save();
		});
	}

	/** What every signal about a request carries: no signer's name or email, since signals also go to webhooks. */
	public static function signal(SignRequest $request): array {
		return array(
			'request_id' => (int)$request->key,
			'title'      => (string)$request->get('snr_title'),
			'status'     => $request->status(),
		);
	}

	/**
	 * Start a fresh draft from any request's layout: the same document, people
	 * and boxes, with nothing signed and nothing sent.
	 */
	public static function copyAsDraft(SignRequest $from, int $user_id): SignRequest {
		$source = new File((int)$from->get('snr_fil_file_id_source'), true);
		$bytes = $source->read_bytes();
		if (!is_string($bytes) || $bytes === '') throw new SignRefusal('The document could not be read from storage. Try again.');
		$file = File::createFromBytes($bytes, Sign::STORED_SOURCE_NAME, 'application/pdf', $user_id, array(
			'fil_source' => Sign::FILE_SOURCE,
			'fil_private' => false,
			'fil_min_permission' => Sign::SENDER_LEVEL,
		));
		unset($bytes);
		$from_id = (int)$from->key;

		return DbConnector::transaction(function () use ($from, $from_id, $file, $user_id) {
			$copy = new SignRequest(NULL);
			$copy->set('snr_usr_user_id', $user_id);
			$copy->set('snr_title', (string)$from->get('snr_title'));
			$copy->set('snr_message', (string)$from->get('snr_message'));
			$copy->set('snr_in_order', (bool)$from->get('snr_in_order'));
			$copy->set('snr_only_signer', $from->onlySigner());
			$copy->set('snr_fil_file_id_source', (int)$file->key);
			$copy->set('snr_upload_sha256', (string)$from->get('snr_upload_sha256'));
			$copy->set('snr_pages', $from->pages());
			$copy->set('snr_upload_warnings', $from->uploadWarnings());
			$copy->set('snr_expire_days', (int)$from->get('snr_expire_days'));
			$copy->set('snr_remind_days', (int)$from->get('snr_remind_days'));
			$copy->save();
			$copy->load();
			$id = (int)$copy->key;

			$map = array();
			foreach (SignTurns::signers($from_id, true) as $person) {
				$signer = new SignSigner(NULL);
				$signer->set('sns_snr_sign_request_id', $id);
				foreach (array('sns_role', 'sns_name', 'sns_email', 'sns_order', 'sns_passkey_required') as $column) $signer->set($column, $person->get($column));
				$signer->save();
				$map[(int)$person->key] = (int)$signer->key;
			}
			foreach (self::fields($from_id) as $box) {
				$signer_id = $map[(int)$box->get('snf_sns_sign_signer_id')] ?? 0;
				if (!$signer_id) continue;
				$field = new SignField(NULL);
				$field->set('snf_snr_sign_request_id', $id);
				$field->set('snf_sns_sign_signer_id', $signer_id);
				foreach (array('snf_kind', 'snf_page', 'snf_x', 'snf_y', 'snf_w', 'snf_h', 'snf_required', 'snf_label', 'snf_size') as $column) {
					$field->set($column, $box->get($column));
				}
				$field->save();
			}
			SignLog::append($id, null, 'created', array(
				'copied_from' => $from_id,
				'pages'       => count($copy->pages()),
				'user_id'     => $user_id,
			));
			return $copy;
		});
	}

	/** What an upload warning means, in words for the admin. */
	public static function warningWords(string $warning): string {
		switch ($warning) {
			case PdfWriter::WARN_RESTRICTIONS_REMOVED:
				return 'The author of this PDF had locked it against editing. That lock was removed so it can be signed.';
			case PdfWriter::WARN_SIGNATURE_REMOVED:
				return 'This PDF carried a digital signature. Preparing it for signing removed that signature.';
		}
		return $warning;
	}
}
