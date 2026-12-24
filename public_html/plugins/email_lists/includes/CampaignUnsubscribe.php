<?php
/**
 * CampaignUnsubscribe — the unsubscribe button a mail program shows beside the
 * sender's name (one-click unsubscribe, RFC 8058).
 *
 * A campaign to a mailing list carries two headers: List-Unsubscribe, a link
 * naming the person and the list, and List-Unsubscribe-Post, which says the
 * link takes a POST. Pressing the button makes the person's mail service send
 * that POST itself, with no cookies, and it must be answered without a
 * redirect; opened in a browser, the same link shows a page with a button
 * (logic/unsubscribe_logic.php).
 *
 * The link is signed with a key only this site holds, so nobody can write one
 * for somebody else. It says nothing but who and which list, can only take
 * that person off that list, and does not expire: an old email's button works.
 *
 * @version 1.0
 */
class CampaignUnsubscribe {

	/** A name page: emails hold this address for years, so it never moves with the lists area's word. */
	const PAGE_PATH = '/email_lists/unsubscribe';

	const KEY_PURPOSE = 'email-list-unsubscribe';

	/** The signed "this person, this list", or null on a site with no secret key yet. */
	public static function token(int $user_id, int $mailing_list_id): ?string {
		$signature = self::signature($user_id, $mailing_list_id);
		return $signature === null ? null : $user_id . '.' . $mailing_list_id . '.' . $signature;
	}

	/** @return array{user_id:int, mailing_list_id:int}|null null for a token this site did not sign */
	public static function read(string $token): ?array {
		if (!preg_match('~^([1-9][0-9]{0,17})\.([1-9][0-9]{0,17})\.([A-Za-z0-9_-]{43})$~D', $token, $m)) {
			return null;
		}
		$expected = self::signature((int)$m[1], (int)$m[2]);
		if ($expected === null || !hash_equals($expected, $m[3])) {
			return null;
		}
		return array('user_id' => (int)$m[1], 'mailing_list_id' => (int)$m[2]);
	}

	/**
	 * Put the two headers on a list campaign's message. A site with no secret
	 * key, or one served without https (which the button requires), sends the
	 * campaign without them; its footer link is there either way.
	 */
	public static function add_headers(EmailMessage $message, User $user, MailingList $list): void {
		$token = self::token((int)$user->key, (int)$list->key);
		$link = $token === null ? '' : LibraryFunctions::get_absolute_url(self::PAGE_PATH . '?t=' . $token);
		if (stripos($link, 'https://') !== 0) {
			return;
		}
		$message->header('List-Unsubscribe', '<' . $link . '>');
		$message->header('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
	}

	/**
	 * Take the person off the list. The signed link is the permission: nobody
	 * is signed in. Someone already off it is left as they are.
	 */
	public static function leave(int $user_id, int $mailing_list_id): void {
		$list = new MailingList($mailing_list_id, TRUE);
		if (!$list->key || !$list->is_user_in_list($user_id)) {
			return;
		}
		SystemBase::rule_checked_write(function () use ($list, $user_id) {
			$list->remove_registrant($user_id);
		});
	}

	private static function signature(int $user_id, int $mailing_list_id): ?string {
		$key = SecretBox::purposeKey(self::KEY_PURPOSE);
		if ($key === null) {
			return null;
		}
		$mac = hash_hmac('sha256', 'v1|' . $user_id . '|' . $mailing_list_id, $key, true);
		return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
	}
}
