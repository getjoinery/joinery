<?php
/**
 * API action: file_text — one stored file's words, as plain text.
 *
 * POST /api/v1/action/file_text (session credential). Param: file_id. This is
 * what the preview window (assets/js/file-preview.js) calls for a document on
 * Drive and on the admin Files pages.
 *
 * It returns the document's text and nothing else: no page is rendered, no
 * markup becomes a document, no font is loaded, no URL is fetched. The parsing
 * happens in DocumentText's isolated subprocess; this gates, throttles, applies
 * the byte ceiling and hands the bytes down a pipe.
 *
 * Whoever may download the file may read its words here, by the same check
 * (File::is_viewable()). A Private file opens inside its owner's unlock window:
 * with the window closed the answer is {content_locked: true}. A Fortress
 * file's words are read in its owner's browser, never here.
 *
 * @version 1.0.0
 */

/** Previews one address may ask for per window: each may cost a parser process. */
define('FILE_TEXT_RATE', 30);
define('FILE_TEXT_WINDOW', 300);

function file_text_logic(array $input): LogicResult {
	$session = SessionControl::get_instance();
	$user_id = (int)$session->get_user_id();
	if (!$user_id) {
		return LogicResult::error('Sign in required.');
	}

	if (!RequestLogger::check_rate_limit('file_text', FILE_TEXT_RATE, FILE_TEXT_WINDOW)) {
		return LogicResult::render(array(
			'previewable'  => false,
			'reason'       => 'Too many previews in a short time. Wait a minute and try again.',
			'rate_limited' => true,
		));
	}

	// One answer for a file that is not there and one that is not theirs.
	$file_id = (int)($input['file_id'] ?? 0);
	$file = File::check_if_exists($file_id) ? new File($file_id, TRUE) : null;
	if (!$file || !$file->is_viewable($session)) {
		return LogicResult::error('That file is no longer here, or you do not have access to it.');
	}

	$name = (string)$file->get_name();
	$answer = function (array $data) use ($file, $name): LogicResult {
		return LogicResult::render($data + array(
			'filename'   => $name,
			'size_bytes' => $file->plain_size_bytes(),
			'truncated'  => false,
		));
	};

	if ($file->is_encrypted()) {
		return $answer(array(
			'previewable' => false,
			'reason'      => 'This file is end-to-end encrypted, so only its owner\'s browser can read it.',
		));
	}
	if ($file->is_sealed() && (int)$file->get('fil_usr_user_id') !== $user_id) {
		return $answer(array(
			'previewable' => false,
			'reason'      => 'This file is Private, so it opens only for its owner.',
		));
	}

	$mime = DocumentText::bestMimeGuess($file->get('fil_type'), $name);
	if (!DocumentText::isExtractable($mime)) {
		return $answer(array(
			'previewable' => false,
			'reason'      => 'This kind of file cannot be shown as text. Download it to open it.',
		));
	}

	$log = function (bool $ok, string $note = '') use ($file, $user_id): void {
		RequestLogger::log('file_text', 'file ' . (int)$file->key . $note, $ok, array('user_id' => $user_id));
	};

	// From the recorded size, before a byte is fetched or opened. A refusal
	// counts against the throttle like a read.
	if ($file->plain_size_bytes() > FilePreview::MAX_BYTES) {
		$log(false, ' too large');
		return $answer(array(
			'previewable' => true,
			'status'      => DocumentText::TOO_LARGE,
			'category'    => DocumentText::categoryForMime($mime),
			'text'        => '',
		));
	}

	try {
		$bytes = $file->read_plain_bytes();
	} catch (VaultLockedException $e) {
		return LogicResult::render(array('content_locked' => true));
	} catch (Throwable $e) {
		error_log('file_text: file ' . (int)$file->key . ' could not be opened: ' . $e->getMessage());
		$bytes = null;
	}
	if ($bytes === null) {
		$log(false, ' unreadable');
		return LogicResult::error('This file could not be read.');
	}

	$extract = DocumentText::extractBytes($bytes, $mime, FilePreview::MAX_CHARS);
	unset($bytes);
	$log($extract['status'] === DocumentText::OK);

	if ($extract['status'] === DocumentText::SKIPPED) {
		return $answer(array(
			'previewable' => false,
			'reason'      => 'This kind of file cannot be shown as text. Download it to open it.',
		));
	}
	return $answer(array(
		'previewable' => true,
		'status'      => $extract['status'],
		'category'    => $extract['category'] ?: DocumentText::categoryForMime($mime),
		'text'        => $extract['text'],
		'truncated'   => DocumentText::wasTruncated($extract['text']),
	));
}

function file_text_logic_descriptor(): array {
	return array(
		'description'      => 'Return one stored file\'s words as plain text, without opening the file. Whoever may download the file may read them. A Private file answers content_locked until its owner\'s vault is unlocked.',
		'requires_session' => true,
		'requires_setting' => 'files_active',
		'mutates'          => false,
		'auth'             => array('min_user_permission' => 0, 'capability' => 'read'),
		'input'            => array(
			'file_id' => array('type' => 'int', 'required' => true, 'min' => 1, 'label' => 'File id'),
		),
	);
}
?>
