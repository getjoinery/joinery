<?php
/**
 * SignTurns - whose turn it is, and inviting them.
 *
 * With "sign in order" off, every signer's turn is now. With it on, signers
 * go one group at a time by their order number: the turn belongs to those who
 * have not signed and carry the lowest number among those who have not.
 *
 * Copy recipients never have a turn; they only receive the finished PDF.
 *
 * @version 1.0.0
 */
class SignTurns {

	/** @return SignSigner[] every signer (not copy recipients) of a request, by order then id */
	public static function signers(int $request_id, bool $with_copies = false): array {
		$all = new MultiSignSigner(array('sns_snr_sign_request_id' => $request_id), array('sns_order' => 'ASC', 'sns_sign_signer_id' => 'ASC'));
		$out = array();
		foreach ($all as $signer) {
			if ($with_copies || $signer->isSigner()) $out[] = $signer;
		}
		return $out;
	}

	/** @return SignSigner[] the signers whose turn it is now */
	public static function current(SignRequest $request): array {
		$waiting = array();
		foreach (self::signers((int)$request->key) as $signer) {
			if ($signer->get('sns_status') !== SignSigner::SIGNED) $waiting[] = $signer;
		}
		if (!$request->get('snr_in_order') || !$waiting) return $waiting;
		$first = min(array_map(function ($s) { return (int)$s->get('sns_order'); }, $waiting));
		return array_values(array_filter($waiting, function ($s) use ($first) { return (int)$s->get('sns_order') === $first; }));
	}

	/** Whether it is this signer's turn. */
	public static function isTurn(SignRequest $request, SignSigner $signer): bool {
		foreach (self::current($request) as $due) {
			if ((int)$due->key === (int)$signer->key) return true;
		}
		return false;
	}

	/**
	 * Inside the caller's transaction, with the request row locked: make a
	 * link for everyone whose turn has come and who has not been invited, mark
	 * them invited and log it. Returns what to mail once the transaction has
	 * committed (SignMail::invitations()).
	 *
	 * @return array<int, array{signer: SignSigner, token: string}>
	 */
	public static function inviteDue(SignRequest $request): array {
		$out = array();
		foreach (self::current($request) as $signer) {
			if ($signer->get('sns_status') !== SignSigner::WAITING) continue;
			$minted = SignLink::mint($signer);
			$signer->set('sns_status', SignSigner::INVITED);
			$signer->set('sns_invited_time', gmdate('Y-m-d H:i:s'));
			$signer->save();
			SignLog::append((int)$request->key, (int)$signer->key, 'invited',
				array('email' => (string)$signer->get('sns_email'), 'name' => (string)$signer->get('sns_name')), false);
			$out[] = array('signer' => $signer, 'token' => $minted['token']);
		}
		if ($out) {
			// Reminders count their days from the last time anyone was written to.
			$request->set('snr_last_remind_time', gmdate('Y-m-d H:i:s'));
			$request->save();
		}
		return $out;
	}
}
