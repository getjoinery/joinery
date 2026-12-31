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
 *   editorFor()    what a type and a name can be edited as in the text editor
 *   editorForFile() the same for one File, for one person who may write it
 *   tags()         the window's style and script tags, for a page that offers it
 *   editorTags()   the text editor's, and the fields it types in
 *   buttons()      the Preview and Edit buttons for one File
 *
 * A kind is a UI hint: it draws a button and decides nothing about what a
 * parser is handed. The text path re-sniffs the bytes in its sandbox
 * (DocumentText); a picture and a PDF are decoded by the browser from bytes it
 * fetched through the file's own gate.
 *
 * The text editor (assets/js/text-editor.js, JoineryTextEditor) opens a Drive
 * text file in the same window: Markdown in the Markdown editor, everything
 * else in a plain box. What it saves is a new version, through Drive's upload,
 * where the right to write the file is decided.
 *
 * @version 1.1.0 - the text editor: editorFor(), editorForFile(), editorTags(), and its pencil in buttons()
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

	/** The largest file the text editor opens, in bytes. */
	const EDIT_MAX_BYTES = 2097152;

	/** The categories (DocumentText::CATEGORY) that are text through and through, so a text editor can keep them whole. */
	const EDITED_CATEGORIES = array('text', 'html', 'xml', 'ics');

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

	/**
	 * What the text editor opens a type and a name as: 'markdown', 'text' or
	 * null. Both must say text where both are known: a document stored as
	 * text/plain is not one. JoineryDocText.editorFor() is this rule in the
	 * browser, for a file only the browser can name.
	 */
	public static function editorFor($declared, ?string $filename): ?string {
		$mime = DocumentText::bestMimeGuess($declared, $filename);
		$by_name = DocumentText::mimeForExtension($filename);
		foreach ($by_name === null ? array($mime) : array($mime, $by_name) as $type) {
			if (!in_array(DocumentText::categoryForMime($type), self::EDITED_CATEGORIES, true)) {
				return null;
			}
		}
		return $by_name === 'text/markdown' || in_array($mime, array('text/markdown', 'text/x-markdown'), true)
			? 'markdown' : 'text';
	}

	/**
	 * What the text editor opens $file as for $user_id: 'markdown', 'text', or
	 * null when it cannot. For a Fortress file 'device': only the browser that
	 * opens it knows its name, and asks JoineryDocText.editorFor() then. A
	 * live Drive file this person may write, no larger than EDIT_MAX_BYTES; a
	 * Private one only for its owner, whose vault opens it.
	 *
	 * @param int|null $stored_size the size of its stored bytes, where the caller has it already (a listing)
	 */
	public static function editorForFile(File $file, int $user_id, ?int $stored_size = null): ?string {
		if ($file->get('fil_delete_time') || $file->get('fil_source') !== File::SOURCE_DRIVE
				|| !Globalvars::get_instance()->get_setting('drive_active')
				|| ($file->is_sealed() && (int)$file->get('fil_usr_user_id') !== $user_id)) {
			return null;
		}
		$editor = $file->is_encrypted() ? 'device' : self::editorFor($file->get('fil_type'), (string)$file->get_name());
		if ($editor === null) {
			return null;
		}
		$size = $file->is_sealed() || $stored_size === null ? $file->plain_size_bytes() : $stored_size;
		$most = $file->is_encrypted() ? DriveHelper::encrypted_size_ceiling(self::EDIT_MAX_BYTES) : self::EDIT_MAX_BYTES;
		return $size <= $most && DriveHelper::can_write(DriveHelper::ENTITY_FILE, $file, $user_id) ? $editor : null;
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
	 * The text editor's script, and the two fields it types in: a Markdown one
	 * and a plain one, each in a template the script copies when a file opens.
	 * Goes after tags(), in a page that offers the editor.
	 */
	public static function editorTags(): string {
		$form = new FormWriterV2HTML5('jy_text_editor');
		$fields = array(
			'markdown' => array('markdownmode' => true, 'rows' => 20),
			'text'     => array('rows' => 20),
		);
		ob_start();
		try {
			// Outside the templates: a tag inside one never loads.
			FormWriterV2HTML5::emitEditorAssets('markdown');
			foreach ($fields as $editor => $options) {
				echo '<template id="jy-text-editor-' . $editor . '">';
				$form->textbox('jy_text_editor_' . $editor, '', $options);
				echo '</template>' . "\n";
			}
		} finally {
			$html = (string)ob_get_clean();
		}
		return $html
			. PageScript::json('jy-text-editor-config', array('maxBytes' => self::EDIT_MAX_BYTES)) . "\n"
			. PageScript::src('assets/js/drive-upload.js', false) . "\n"
			. PageScript::src('assets/js/text-editor.js', false) . "\n";
	}

	/**
	 * The buttons a server-drawn page shows for one file: an eye that opens the
	 * preview window, and a pencil that opens the file in a Drive opener (the
	 * document editor) or in the text editor, whose tags the page carries
	 * (editorTags()). Empty when it can be neither shown nor edited here.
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
		$here = $file->bytes_present() && $file->is_viewable($session);
		$kind = $here ? self::kindForFile($file, $user_id) : null;
		// A Fortress file's name is unknown here: Drive's page is where it is edited.
		$editor = $here && !isset($edit['url']) ? self::editorForFile($file, $user_id) : null;
		$text = in_array($editor, array('markdown', 'text'), true) ? array(
			'id'     => (int)$file->key,
			'name'   => $name,
			'editor' => $editor,
			'sealed' => $file->is_sealed(),
		) : null;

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
				'edit'   => isset($edit['url']) ? array('label' => $edit['label'], 'url' => $edit['url'])
					: ($text !== null ? array('label' => 'Edit', 'text' => $text) : null),
			);
			$html .= self::button('eye', 'Preview', $name, $labelled, self::data('jy-preview', $data));
		}
		if (isset($edit['url'])) {
			$html .= self::button('pencil', $edit['label'], $name, $labelled, '', $edit['url']);
		} elseif ($text !== null) {
			$html .= self::button('pencil', 'Edit', $name, $labelled, self::data('jy-text-edit', $text));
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

	private static function data(string $name, array $value): string {
		return 'data-' . $name . '="' . self::attr((string)json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE)) . '"';
	}

	private static function attr(string $value): string {
		return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
	}
}
