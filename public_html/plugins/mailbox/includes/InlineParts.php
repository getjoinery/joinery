<?php
/**
 * Which parts of a message are pictures in its body, and which are attachments.
 *
 * A part is inline when the message's HTML body shows it: an <img src="cid:X">
 * (or any cid: URL) whose X is the part's Content-ID. Everything else is an
 * attachment, whatever its Content-Disposition says. Inside multipart/related
 * the disposition is advisory at best (RFC 2387 § 4 tells a reader to ignore
 * it), real senders get it wrong both ways (Gmail stamps a Content-ID on every
 * attachment; Python and some mailers mark referenced pictures "attachment"),
 * and the body's own reference is the one fact that decides what the person
 * sees. The browser parser (assets/mailbox_mime.js, MailboxMime.inlineIds)
 * applies the same rule to the same references.
 *
 * The reference is read the way the reader resolves it
 * (MailboxService::resolveInlineImages): the cid: URL's value, URL-decoded,
 * with any angle brackets trimmed.
 *
 * @version 1.1 - reading the references takes time in step with the body's size, and at most MOST_IDS are kept
 * @version 1.0
 */
final class InlineParts {

	/**
	 * A cid: URL in an HTML body; group 1 is its value. Without (*NO_START_OPT)
	 * PCRE looks, at every match, through the rest of the body for a C and for a
	 * c: a body full of references then takes time in the square of its size.
	 */
	const CID_URL = '/(*NO_START_OPT)cid:([^"\'\s>]+)/i';

	/** So many different Content-IDs are read of one body; a message has at most MimeParse::MAX_PARTS parts. */
	const MOST_IDS = 5000;

	/** The Content-ID a cid: URL value names. */
	public static function idFromReference(string $value): string {
		return trim(rawurldecode($value), " \t<>");
	}

	/** The Content-IDs an HTML body shows, as a set (id => true). */
	public static function referencedIds(?string $html): array {
		$ids = array();
		if ($html === null || $html === '' || stripos($html, 'cid:') === false) {
			return $ids;
		}
		// What CID_URL finds, one at a time: a list of every match of a large body does not fit in memory.
		$small = strtolower($html);
		for ($at = 0; count($ids) < self::MOST_IDS && ($at = strpos($small, 'cid:', $at)) !== false; $at += $long) {
			$at += 4;
			$long = strcspn($html, "\"'> \t\r\n\v\f", $at);
			$id = self::idFromReference(substr($html, $at, $long));
			if ($id !== '') {
				$ids[$id] = true;
			}
		}
		return $ids;
	}

	/** Whether a part with this Content-ID is shown by a body referencing $ids. */
	public static function isInline(?string $content_id, array $ids): bool {
		$id = trim((string)$content_id, " \t<>");
		return $id !== '' && isset($ids[$id]);
	}
}
