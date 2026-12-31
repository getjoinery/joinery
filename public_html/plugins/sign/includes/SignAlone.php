<?php
/**
 * SignAlone - "I am the only signer": an admin signs a draft of their own
 * there and then, and downloads it.
 *
 * Nothing is sent, so there is no link, no invitation, no expiry and no mail,
 * and a site that cannot send email can still do this. The document stays an
 * editable draft until the moment it is signed; signing takes it from `draft`
 * to `finishing` in one call, and the finished PDF is made in that same call.
 * When it cannot be made at once, the task makes it, as for any request.
 *
 * The signer is whoever is signed in and presses the button: their name and
 * email come from their account, never from the browser. The steps that do not
 * depend on a link are SignSigning's own.
 *
 * With "Confirm with my passkey" ticked on the draft, their passkey signs what
 * they sign, as for a signer sent a link (SignPasskey). The tick is the
 * signer's own choice about their own passkey, so it counts only while the
 * admin who signs has one.
 *
 * See plugins/sign/docs/overview.md.
 *
 * @version 1.2.0 - refused to an administrator in the account through Log in as user
 * @version 1.1.0 - Confirm with my passkey
 */
class SignAlone {

	/** What the signer agrees to, shown by the button. Kept on the request as its consent text. */
	const AGREEMENT = 'By pressing Finish and sign, you agree to sign this document electronically.';
	/** How long the task leaves the finished PDF to the call that signed. */
	const FINISH_HERE_SECONDS = 120;

	/** The name and email an admin signs under. */
	public static function identity(int $user_id): array {
		$user = new User($user_id, true);
		$name = trim($user->get('usr_first_name') . ' ' . $user->get('usr_last_name'));
		return array(
			'name'  => SignRequests::line($name !== '' ? $name : SignPeople::name($user_id), 120),
			'email' => strtolower(trim((string)$user->get('usr_email'))),
		);
	}

	/** @return string[] what stops a draft being signed, in words for the admin */
	public static function problems(SignRequest $request): array {
		$problems = array();
		$visitor = Sign::visitorRefusal((int)SessionControl::get_instance()->get_user_id());
		if ($visitor !== null) $problems[] = $visitor;
		$available = Sign::availability();
		if (!$available['ok']) $problems[] = (string)$available['problem'];
		$fields = SignRequests::fields((int)$request->key);
		$problems = array_merge($problems, SignRequests::layoutProblems($request, $fields));
		foreach ($fields as $field) {
			if ($field->get('snf_kind') === SignField::SIGNATURE) return $problems;
		}
		$problems[] = 'Place a signature box on the document first.';
		return $problems;
	}

	/**
	 * What the signing page draws: the document step, as a signer's link
	 * would show it to this admin.
	 *
	 * @return array{state: array, layout: string}
	 * @throws SignRefusal
	 */
	public static function page(SignRequest $request, int $user_id): array {
		$signer = self::stand($request, $user_id);
		return array(
			'state'  => array(
				'step'    => 'document',
				'title'   => (string)$request->get('snr_title'),
				'name'    => (string)$signer->get('sns_name'),
				'passkey' => $signer->needsPasskey(),
			) + SignSigning::documentState($request, $signer),
			'layout' => self::layout($request, $signer),
		);
	}

	/**
	 * The first press of Finish by an admin who confirms with their passkey:
	 * check everything as sign() would, then answer the options for their
	 * passkey to sign the statement. The draft stays a draft.
	 *
	 * @param array $input as for sign()
	 * @return array{passkey_options: array}
	 * @throws SignRefusal
	 */
	public static function passkeyOptions(int $request_id, array $input, int $user_id): array {
		// The caller's level was checked; what is written is the nonce of
		// their own confirmation.
		return SystemBase::rule_checked_write(function () use ($request_id, $input, $user_id) {
			$request = new SignRequest($request_id, true);
			$ready = self::ready($request, $input, $user_id, false);
			if (!$ready['signer']->needsPasskey()) throw new SignRefusal('This document is not set to be confirmed with your passkey.');
			return array('passkey_options' => SignPasskey::options(array('request' => $request, 'signer' => $ready['signer']), $ready['p']));
		});
	}

	/**
	 * Sign the draft and make the finished PDF.
	 *
	 * @param array $input values, signature_png, initials_png, how: as SignSigning::finish(); layout: page()'s;
	 *                     passkey: the passkey's answer to passkeyOptions(), when it was asked
	 * @return SignRequest completed, or finishing when the PDF could not be made at once
	 * @throws SignRefusal
	 */
	public static function sign(int $request_id, array $input, int $user_id): SignRequest {
		// The caller's level was checked, and the draft is one whose only
		// signer is the caller: the signature written is their own.
		return SystemBase::rule_checked_write(function () use ($request_id, $input, $user_id) {
			$request = DbConnector::transaction(function ($db) use ($request_id, $input, $user_id) {
				return self::signLocked(SignRequests::lock($db, $request_id), $input, $user_id);
			});
			SignalBus::dispatch('sign.signed', SignRequests::signal($request));
			try {
				SignFinisher::finish($request, true);
			} catch (Throwable $e) {
				// The signature is stored; the task finishes what is left.
				error_log('[sign] finishing request ' . $request_id . ' after signing threw: ' . $e->getMessage());
			}
			return new SignRequest($request_id, true);
		});
	}

	/**
	 * Everything is checked and written under the request's lock, so what is
	 * signed is the draft as it stands, once.
	 */
	private static function signLocked(SignRequest $request, array $input, int $user_id): SignRequest {
		$ready = self::ready($request, $input, $user_id, true);
		$signer = $ready['signer'];
		$p = $ready['p'];
		$entry = array('user_id' => $user_id);
		if ($signer->needsPasskey()) {
			$entry += SignPasskey::keep($signer, SignPasskey::confirm(array('request' => $request, 'signer' => $signer), $p, $input['passkey'] ?? null));
		}
		// Used once: signing saves the signer without it.
		$signer->set('sns_passkey_nonce', null);
		$signer->set('sns_passkey_nonce_time', null);
		SignSigning::proofRun($p);

		$id = (int)$request->key;
		$signer_id = (int)$signer->key;
		$request->save();
		SignLog::append($id, null, 'only_signer', array(
			'email'         => (string)$signer->get('sns_email'),
			'name'          => (string)$signer->get('sns_name'),
			'pages'         => count($request->pages()),
			'source_sha256' => (string)$request->get('snr_source_sha256'),
			'user_id'       => $user_id,
		));
		SignLog::append($id, $signer_id, 'consented', array('disclosure_sha256' => hash('sha256', self::AGREEMENT)));
		SignSigning::record($request, $signer, $p, gmdate('Y-m-d H:i:s'), $entry);
		SignSigning::allSigned($request, time() + self::FINISH_HERE_SECONDS);
		return $request;
	}

	/**
	 * Everything that must hold before this admin can sign the draft, and
	 * what they would sign. The document's fingerprint, the words agreed to
	 * and whose request it is are set on $request, not saved.
	 *
	 * @param bool $answered a passkey, when one is needed, has been asked and has answered
	 * @return array{signer: SignSigner, p: array} p: SignSigning::entries()'s answer
	 * @throws SignRefusal
	 */
	private static function ready(SignRequest $request, array $input, int $user_id, bool $answered): array {
		if ($request->status() !== SignRequest::DRAFT) throw new SignRefusal('This document has already been signed or sent.');
		$signer = self::stand($request, $user_id);
		$problems = self::problems($request);
		if ($problems) throw new SignRefusal(implode(' ', $problems));
		if (!hash_equals(self::layout($request, $signer), (string)($input['layout'] ?? ''))) {
			throw new SignRefusal('The document was changed after you opened it here. Reload the page and look at it again before you sign.');
		}
		$p = SignSigning::entries($request, $signer, $input, $answered && $signer->needsPasskey() ? SignPasskey::askedAt($signer) : time());

		$source = new File((int)$request->get('snr_fil_file_id_source'), true);
		$bytes = $source->read_bytes();
		if (!is_string($bytes) || $bytes === '') throw new SignRefusal('The document could not be read from storage. Try again.');
		$request->set('snr_usr_user_id', $user_id);
		$request->set('snr_source_sha256', hash('sha256', $bytes));
		$request->set('snr_disclosure', self::AGREEMENT);
		return array('signer' => $signer, 'p' => $p);
	}

	/**
	 * Put this admin in the only signer's place, and the request in their time
	 * zone. Set on the two objects only; signing is what saves them.
	 *
	 * @throws SignRefusal
	 */
	private static function stand(SignRequest $request, int $user_id): SignSigner {
		$signers = SignTurns::signers((int)$request->key, true);
		if (!$request->onlySigner() || count($signers) !== 1) {
			throw new SignRefusal('This document is not set up for one signer. Open it in the editor and tick "I am the only signer".');
		}
		$visitor = Sign::visitorRefusal($user_id);
		if ($visitor !== null) throw new SignRefusal($visitor);
		$signer = $signers[0];
		$me = self::identity($user_id);
		$signer->set('sns_name', $me['name']);
		$signer->set('sns_email', $me['email']);
		$signer->set('sns_usr_user_id', $user_id);
		if ($signer->needsPasskey() && !SignPasskey::usable($user_id)) $signer->set('sns_passkey_required', false);
		$zone = SessionControl::get_instance()->get_timezone('UTC');
		$request->set('snr_timezone', LibraryFunctions::time_zone_name($zone) ?: 'UTC');
		return $signer;
	}

	/** The fingerprint of the title, the boxes and whether a passkey confirms, so what was looked at is what is signed. */
	private static function layout(SignRequest $request, SignSigner $signer): string {
		$state = SignRequests::state($request);
		return hash('sha256', (string)json_encode(array($state['title'], $state['fields'], $signer->needsPasskey())));
	}
}
