<?php
/**
 * FilePreview — reading a stored file in the page, without opening it.
 *
 * One window (assets/js/file-preview.js, JoineryFilePreview) shows a file's
 * pages, picture or words wherever files are listed: the mail reader, Drive
 * and the admin Files pages. This class says which files it can show and how,
 * and writes what a server-drawn page needs to offer it.
 *
 *   kindFor()      what a type and a name can be shown as
 *   kindForFile()  the same for one File, for one viewer
 *   tags()         the window's style and script tags, for a page that offers it
 *   buttons()      the Preview and Open in editor buttons for one File
 *
 * A kind is a UI hint: it draws a button and decides nothing about what a
 * parser is handed. The text path re-sniffs the bytes in its sandbox
 * (DocumentText); a picture and a PDF are decoded by the browser from bytes it
 * fetched through the file's own gate.
 *
 * @version 1.0.1 - a file that is not public is opened by a signed address, as in Drive's listing
 * @version 1.0.0
 */
class FilePreview {

	/** Characters a text preview returns, on the server and in the browser alike. */
	const MAX_CHARS = 200000;

	/** The largest file a text preview reads, in bytes. */
	const MAX_BYTES = 15728640;

	/**
	 * Picture types the window shows. SVG is deliberately absent: it is markup
	 * wearing an image's name, and it previews as text, the safer answer.
	 */
	const IMAGE_MIMES = array(
		'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif', 'image/bmp',
	);

	/** Extensions that name one of those: a declared type is often octet-stream. */
	const IMAGE_EXTENSIONS = array('png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'bmp');

	/**
	 * What a preview can offer for a type and a name: 'pdf', 'text', 'image' or
	 * null.
	 *
	 * A PDF is 'pdf': the browser draws its pages and reads its words with
	 * pdf.js (assets/js/joinery-pdf-pages.js), and nothing in it is run. A
	 * picture is the one preview that is not extraction, there being no text in
	 * it to pull out; the window says it is decoded as an image.
	 */
	public static function kindFor($declared, ?string $filename): ?string {
		if (DocumentText::bestMimeGuess($declared, $filename) === 'application/pdf') {
			return 'pdf';
		}
		if (DocumentText::canPreview($declared, $filename)) {
			return 'text';
		}
		if (in_array(DocumentText::normalizeMime($declared), self::IMAGE_MIMES, true)) {
			return 'image';
		}
		$ext = strtolower((string)pathinfo((string)$filename, PATHINFO_EXTENSION));
		return in_array($ext, self::IMAGE_EXTENSIONS, true) ? 'image' : null;
	}

	/**
	 * What $file can be shown as to $user_id, or null. Null for a deleted file
	 * and for one whose bytes this viewer's window cannot open: a Fortress
	 * file, which only its owner's browser opens (Drive's page asks
	 * JoineryFilePreview.kindFor once it has), and a Private file of somebody
	 * else's. This does not authorize; the file's own gate does, when its bytes
	 * or words are asked for.
	 */
	public static function kindForFile(File $file, int $user_id): ?string {
		if ($file->get('fil_delete_time') || $file->is_encrypted()) {
			return null;
		}
		if ($file->is_sealed() && (int)$file->get('fil_usr_user_id') !== $user_id) {
			return null;
		}
		return self::kindFor($file->get('fil_type'), (string)$file->get_name());
	}

	/** The style and script tags of the window. $on_device adds the reader for end-to-end encrypted files. */
	public static function tags(bool $on_device = false): string {
		$css = 'assets/css/file-preview.css';
		return '<link rel="stylesheet" href="/' . $css . '?v=' . (@filemtime(PathHelper::getIncludePath($css)) ?: '1') . '">' . "\n"
			. PageScript::src('assets/js/joinery-pdf-pages.js', false) . "\n"
			. ($on_device ? PageScript::src('assets/js/document-text.js', false) . "\n" : '')
			. PageScript::src('assets/js/file-preview.js', false) . "\n";
	}

	/**
	 * The buttons a server-drawn page shows for one file: an eye that opens the
	 * preview window, and a pencil that opens the file in a Drive opener (the
	 * document editor). Empty when it can be neither shown nor edited here.
	 *
	 * The pencil is for a file this person can read in Drive, their own or one
	 * shared with them. An admin's look at a member's file is a look: the
	 * editor would refuse them, so it is not offered.
	 *
	 * @param bool $labelled words beside the icons (a page about one file) rather than icons alone (a row)
	 */
	public static function buttons(File $file, SessionControl $session, bool $labelled = false): string {
		$user_id = (int)$session->get_user_id();
		$name = (string)$file->get_name();
		$edit = self::openerFor($file, $user_id);
		$kind = $file->bytes_present() && $file->is_viewable($session) ? self::kindForFile($file, $user_id) : null;

		$html = '';
		if ($kind !== null) {
			$data = array(
				'id'     => (int)$file->key,
				'name'   => $name,
				'size'   => $file->plain_size_bytes(),
				'kind'   => $kind,
				// Seen by is_viewable() above, so it may be handed the address Drive's listing gives.
				'url'    => $file->is_public() ? $file->get_url('original') : $file->mintSignedUrl('original', 3600),
				'sealed' => $file->is_sealed() || File::source_opens_through_hook($file->get('fil_source')),
				'edit'   => isset($edit['url']) ? array('label' => $edit['label'], 'url' => $edit['url']) : null,
			);
			$html .= self::button('eye', 'Preview', $name, $labelled, 'data-jy-preview="' . self::attr((string)json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE)) . '"');
		}
		if (isset($edit['url'])) {
			$html .= self::button('pencil', $edit['label'], $name, $labelled, '', $edit['url']);
		} elseif (isset($edit['explain'])) {
			$html .= self::button('pencil', $edit['label'], $name, $labelled, 'aria-disabled="true"', null, $edit['explain']);
		}
		return $html === '' ? '' : '<span class="jy-fp-tools">' . $html . '</span>';
	}

	/** Drive's first opener for this file and person that opens it, else the first that says why not, else null. */
	private static function openerFor(File $file, int $user_id): ?array {
		if (!Globalvars::get_instance()->get_setting('drive_active')
				|| $file->get('fil_source') !== File::SOURCE_DRIVE
				|| !DriveHelper::can_read(DriveHelper::ENTITY_FILE, $file, $user_id)) {
			return null;
		}
		$offers = DriveHelper::open_with_for($file, $user_id);
		foreach ($offers as $offer) {
			if (isset($offer['url'])) {
				return $offer;
			}
		}
		return $offers[0] ?? null;
	}

	private static function button(string $icon, string $label, string $name, bool $labelled, string $attrs = '', ?string $href = null, ?string $why = null): string {
		$tag = $href === null ? 'button' : 'a';
		return '<' . $tag . ($href === null ? ' type="button"' : ' href="' . self::attr($href) . '"')
			. ' class="' . ($labelled ? 'btn btn-sm btn-soft-default ' : '') . 'jy-fp-tool jy-fp-tool--' . $icon . '"'
			. ' title="' . self::attr($why ?? $label) . '"'
			. ' aria-label="' . self::attr($label . ': ' . $name . ($why !== null ? '. ' . $why : '')) . '"'
			. ($attrs !== '' ? ' ' . $attrs : '') . '>'
			. ($labelled ? self::attr($label) : '')
			. '</' . $tag . '>';
	}

	private static function attr(string $value): string {
		return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
	}
}
